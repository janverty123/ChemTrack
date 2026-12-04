<?php

namespace App\Filament\Resources\Programmes\Schemas;

use App\Services\GoogleFormLink;
use App\Services\VideoEmbed;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every cycle follows the same fixed path: pre-test, module (readings, then optional assessments),
 * video lesson and post-test. Each part is its own list, so where an item sits decides its cycle,
 * type and order, and teachers never pick them by hand.
 */
class ProgrammeForm
{
    /**
     * Where each type sits in a cycle. Positions are cycle × 1000 + this offset + order in the list,
     * so students always meet the parts in this order and readings come before module assessments.
     *
     * @var array<string, int>
     */
    private const STAGE_OFFSETS = ['pre_test' => 100, 'lesson' => 200, 'checkpoint' => 300, 'video' => 400, 'post_test' => 500];

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('title')->required()->maxLength(255),
                // Label above the switch, like the Title field beside it, so both fields line up.
                Toggle::make('published')->label('Available to enrolled students')->inline(false)->default(false)
                    ->helperText('Leave this off to save a draft. To publish, every part of both cycles must be ready.'),
                Textarea::make('description')->maxLength(3000)->columnSpanFull(),
                Tabs::make('Cycles')->columnSpanFull()->tabs([
                    Tab::make('Cycle 1')->schema(self::cycle(1)),
                    Tab::make('Cycle 2')->schema(self::cycle(2)),
                ]),
            ]);
    }

    /**
     * @return array<int, Section>
     */
    private static function cycle(int $cycle): array
    {
        return [
            self::stage('1. Pre-test', 'Students take this first.', [$cycle, 'pre_test'], [
                self::list($cycle, 'pre_test', 'Add pre-test', self::testFields()),
            ]),
            self::stage('2. Module', 'Students read every reading in order, then take the module assessments.', [$cycle, 'lesson', 'checkpoint'], [
                self::list($cycle, 'lesson', 'Add reading', self::readingFields())->label('Readings')
                    ->helperText('A reading needs a PDF or lesson text.'),
                self::list($cycle, 'checkpoint', 'Add module assessment', [self::title(), self::questions()])->label('Module assessment')
                    ->helperText('Optional. Students take these after all the readings.'),
            ]),
            self::stage('3. Video lesson', 'Students watch these after the module.', [$cycle, 'video'], [
                self::list($cycle, 'video', 'Add video', self::videoFields())->maxItems(10),
            ]),
            self::stage('4. Post-test', 'Students take this last.', [$cycle, 'post_test'], [
                self::list($cycle, 'post_test', 'Add post-test', self::testFields()),
            ]),
        ];
    }

    /**
     * @param  array{0: int, 1: string, 2?: string}  $place  The cycle, the required type and an optional extra type.
     * @param  array<int, Repeater>  $lists
     */
    private static function stage(string $heading, string $description, array $place, array $lists): Section
    {
        [$cycle, $type] = $place;
        $optionalType = $place[2] ?? null;

        return Section::make($heading)->description($description)->compact()
            ->afterHeader([
                Text::make(fn (Get $get): string => self::stageStatus($get, $cycle, $type, $optionalType)[0])
                    ->badge()->color(fn (Get $get): string => self::stageStatus($get, $cycle, $type, $optionalType)[1]),
            ])
            ->schema($lists);
    }

    /**
     * A quick guide while editing. The save itself runs the full check before publishing.
     *
     * @return array{0: string, 1: string}
     */
    private static function stageStatus(Get $get, int $cycle, string $type, ?string $optionalType): array
    {
        $required = array_values($get(self::listName($cycle, $type)) ?? []);
        $optional = $optionalType ? array_values($get(self::listName($cycle, $optionalType)) ?? []) : [];
        if ($required === []) {
            return ['Needs at least 1', 'warning'];
        }
        foreach ([[$type, $required], [$optionalType, $optional]] as [$itemType, $items]) {
            foreach ($items as $item) {
                if (! self::itemReady((string) $itemType, (array) $item)) {
                    return ['Incomplete', 'warning'];
                }
            }
        }

        return ['Ready', 'success'];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function itemReady(string $type, array $item): bool
    {
        if (blank($item['title'] ?? null)) {
            return false;
        }

        return match ($type) {
            'lesson' => filled($item['document_path'] ?? null) || filled(trim((string) ($item['content'] ?? ''))),
            'video' => filled($item['video_url'] ?? null),
            default => ($item['assessment_source'] ?? 'native') === 'google_forms' ? filled($item['google_form_url'] ?? null) : filled($item['questions'] ?? null),
        };
    }

    private static function listName(int $cycle, string $type): string
    {
        return 'cycle'.$cycle.'_'.$type;
    }

    /**
     * @param  array<int, mixed>  $fields
     */
    private static function list(int $cycle, string $type, string $addLabel, array $fields): Repeater
    {
        $place = fn (array $data): array => [...$data, 'cycle' => $cycle, 'type' => $type, 'position' => $cycle * 1000 + self::STAGE_OFFSETS[$type] + (int) ($data['position'] ?? 0)];

        return Repeater::make(self::listName($cycle, $type))->hiddenLabel()
            ->relationship('activities', modifyQueryUsing: fn (Builder $query) => self::inSection($query, $cycle, $type), modifyRecordsUsing: fn ($records) => $records->each->makeVisible('questions'))
            ->orderColumn('position')
            ->mutateRelationshipDataBeforeCreateUsing($place)
            ->mutateRelationshipDataBeforeSaveUsing($place)
            ->defaultItems(0)->maxItems(20)->collapsible()->addActionLabel($addLabel)
            ->itemLabel(fn (array $state): string => filled($state['title'] ?? null) ? $state['title'] : 'Untitled')
            ->schema($fields);
    }

    /**
     * Older activities without a cycle appear in Cycle 1, and saving the programme assigns them to it.
     */
    private static function inSection(Builder $query, int $cycle, string $type): Builder
    {
        return $query->where('type', $type)->where(fn (Builder $query) => $cycle === 1 ? $query->where('cycle', 1)->orWhereNull('cycle') : $query->where('cycle', $cycle));
    }

    private static function title(): TextInput
    {
        return TextInput::make('title')->required()->maxLength(255)->live(onBlur: true);
    }

    /**
     * @return array<int, mixed>
     */
    private static function testFields(): array
    {
        return [
            self::title(),
            Select::make('assessment_source')->label('Format')->options(['native' => 'ChemTrack questions', 'google_forms' => 'Google Form'])->default('native')->required()->live(),
            TextInput::make('google_form_url')->label('Google Form link')->url()->startsWith('https://')->maxLength(2048)->required()->live(onBlur: true)
                ->regex('~^https://(?:docs\.google\.com/forms/|forms\.gle/)~')->validationMessages(['regex' => 'Use a Google Forms link that starts with https://docs.google.com/forms/ or https://forms.gle/.'])
                ->dehydrateStateUsing(fn (?string $state): ?string => GoogleFormLink::resolve($state))
                ->visible(fn (Get $get) => $get('assessment_source') === 'google_forms')
                ->helperText('Students fill in the form inside ChemTrack, then confirm that they submitted it.'),
            self::questions()->visible(fn (Get $get) => $get('assessment_source') !== 'google_forms'),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private static function readingFields(): array
    {
        return [
            self::title(),
            FileUpload::make('document_path')->label('Module PDF')->disk('local')->directory(fn () => 'modules/teacher-'.auth()->id())->visibility('private')->preventFilePathTampering(allowFilePathUsing: fn (string $file): bool => auth()->user()?->role === 'teacher' && str_starts_with($file, 'modules/teacher-'.auth()->id().'/') && ! str_contains($file, '..'))->acceptedFileTypes(['application/pdf'])->maxSize(10240)->downloadable(false)->openable(false)->live()->helperText('PDF up to 10 MB. Original formatting is preserved.'),
            Textarea::make('content')->label('Lesson text')->rows(7)->maxLength(30000)->live(onBlur: true),
            self::videoLink('Optional video')->required(false),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private static function videoFields(): array
    {
        return [
            self::title(),
            self::videoLink('Video link')->required(),
            Textarea::make('content')->label('Note for students')->rows(3)->maxLength(3000)->helperText('Optional. Shown above the video.'),
        ];
    }

    private static function videoLink(string $label): TextInput
    {
        return TextInput::make('video_url')->label($label)->url()->startsWith('https://')->maxLength(2048)->live(onBlur: true)
            ->helperText(function (?string $state): string {
                if (blank($state)) {
                    return 'YouTube, Vimeo and Google Drive videos play inside ChemTrack.';
                }
                $embed = VideoEmbed::resolve($state);
                if ($embed === null) {
                    return 'This link cannot play inside ChemTrack. Students will open it in a new tab.';
                }

                return $embed['provider'] === 'drive'
                    ? 'Plays inside ChemTrack from Google Drive. Share the file with "Anyone with the link".'
                    : 'Plays inside ChemTrack from '.$embed['label'].'.';
            });
    }

    private static function questions(): Repeater
    {
        return Repeater::make('questions')->minItems(1)->maxItems(100)->collapsible()->live()
            ->schema([
                Textarea::make('prompt')->label('Question')->required()->maxLength(2000),
                Repeater::make('options')->simple(TextInput::make('option')->required()->maxLength(1000))->minItems(2)->maxItems(5)->defaultItems(3),
                // Offer only the options that exist above, so an answer can never point at a missing option.
                Select::make('correct')->label('Correct option')->options(fn (Get $get): array => self::correctOptionChoices($get('options')))->required()->helperText('Options are numbered in the order listed above.'),
            ]);
    }

    /**
     * @param  array<array-key, mixed>|null  $options
     * @return array<int, string>
     */
    private static function correctOptionChoices(?array $options): array
    {
        $choices = [];
        foreach (array_values($options ?? []) as $index => $option) {
            $choices[$index] = 'Option '.($index + 1);
        }

        return $choices;
    }
}
