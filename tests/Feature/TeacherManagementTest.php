<?php

namespace Tests\Feature;

use App\Filament\Resources\Programmes\Pages\CreateProgramme;
use App\Filament\Resources\Programmes\Pages\EditProgramme;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\Activity;
use App\Models\Programme;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class TeacherManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_editing_a_student_without_a_new_password_keeps_the_existing_password(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $student = User::factory()->create(['role' => 'student', 'teacher_id' => $teacher->id]);
        $hash = $student->password;
        $this->actingAs($teacher);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(EditUser::class, ['record' => $student->id])
            ->assertFormSet(['password' => null])
            ->fillForm(['category' => 'G'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame($hash, $student->fresh()->password);
        $this->assertSame('G', $student->fresh()->category);
    }

    public function test_each_section_decides_the_cycle_type_and_order_of_its_items(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $this->actingAs($teacher);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(CreateProgramme::class)
            ->fillForm(['title' => 'Teacher-authored programme', 'published' => true, ...$this->completeCycle(1), ...$this->completeCycle(2), 'cycle1_lesson' => [
                ['title' => 'Read this lesson', 'content' => 'A teaching example.'],
                ['title' => 'Read the next lesson', 'content' => 'Another teaching example.'],
            ]])->call('create')->assertHasNoFormErrors();
        $programme = Programme::firstOrFail();
        $this->assertSame($teacher->id, $programme->teacher_id);
        $this->assertTrue($programme->published);
        $cycleOne = $programme->activities->where('cycle', 1);
        $this->assertSame(['Cycle 1 pre-test', 'Read this lesson', 'Read the next lesson', 'Cycle 1 check', 'Cycle 1 video', 'Cycle 1 post-test'], $cycleOne->pluck('title')->values()->all());
        $this->assertSame(['pre_test', 'lesson', 'lesson', 'checkpoint', 'video', 'post_test'], $cycleOne->pluck('type')->values()->all());
        $this->assertSame('Electron', $cycleOne->firstWhere('type', 'checkpoint')->questions[0]['options'][1]);
        $this->assertSame(5, $programme->activities->where('cycle', 2)->count());
    }

    public function test_removing_an_item_from_one_section_leaves_the_other_sections_alone(): void
    {
        $this->actingAsTeacherInPanel();
        Livewire::test(CreateProgramme::class)->fillForm(['title' => 'Draft', 'published' => false, ...$this->completeCycle(1), ...$this->completeCycle(2)])->call('create')->assertHasNoFormErrors();
        $programme = Programme::firstOrFail();
        Livewire::test(EditProgramme::class, ['record' => $programme->id])
            ->assertSet('data.cycle2_video', fn (array $items) => count($items) === 1)
            ->set('data.cycle1_checkpoint', [])->call('save')->assertHasNoFormErrors();
        $this->assertSame(9, $programme->activities()->count());
        $this->assertSame(0, $programme->activities()->where('type', 'checkpoint')->where('cycle', 1)->count());
    }

    public function test_correct_option_must_be_one_of_the_listed_options(): void
    {
        $this->actingAsTeacherInPanel();
        Livewire::test(CreateProgramme::class)
            ->fillForm(['title' => 'Draft with a check', 'published' => false, 'cycle1_checkpoint' => [
                ['title' => 'A short check', 'questions' => [
                    ['prompt' => 'Which particle is negative?', 'options' => [['option' => 'Proton'], ['option' => 'Electron']], 'correct' => 2],
                ]],
            ]])->call('create')->assertHasFormErrors(['cycle1_checkpoint.0.questions.0.correct']);
        $this->assertSame(0, Programme::count());
    }

    public function test_google_form_link_must_point_to_google_forms(): void
    {
        $this->actingAsTeacherInPanel();
        Livewire::test(CreateProgramme::class)
            ->fillForm(['title' => 'Forms draft', 'published' => false, 'cycle1_pre_test' => [
                ['title' => 'Research pre-test', 'assessment_source' => 'google_forms', 'google_form_url' => 'https://example.com/form'],
            ]])->call('create')->assertHasFormErrors(['cycle1_pre_test.0.google_form_url']);
        $this->assertSame(0, Programme::count());
    }

    public function test_a_short_google_form_link_is_saved_as_the_full_link(): void
    {
        Http::fake(['forms.gle/*' => Http::response('', 302, ['Location' => 'https://docs.google.com/forms/d/e/1FAIpQLSdSynthetic/viewform?usp=send_form'])]);
        $this->actingAsTeacherInPanel();
        Livewire::test(CreateProgramme::class)
            ->fillForm(['title' => 'Forms draft', 'published' => false, 'cycle1_pre_test' => [
                ['title' => 'Research pre-test', 'assessment_source' => 'google_forms', 'google_form_url' => 'https://forms.gle/Synthetic123'],
            ]])->call('create')->assertHasNoFormErrors();
        $this->assertSame('https://docs.google.com/forms/d/e/1FAIpQLSdSynthetic/viewform?usp=send_form', Activity::firstOrFail()->google_form_url);
    }

    public function test_publishing_an_incomplete_programme_names_the_missing_stages(): void
    {
        $this->actingAsTeacherInPanel();
        $page = Livewire::test(CreateProgramme::class)
            ->fillForm(['title' => 'Half ready', 'published' => true, 'cycle1_lesson' => [
                ['title' => 'Read this lesson', 'content' => 'A teaching example.'],
            ]])->call('create')->assertHasFormErrors(['published']);
        $message = $page->errors()->first('data.published');
        $this->assertStringContainsString('Cycle 1: Pre-test, Video lesson, Post-test', $message);
        $this->assertStringContainsString('Cycle 2: Pre-test, Module, Video lesson, Post-test', $message);
        $page->assertNotified('The programme was not saved');
        $this->assertSame(0, Programme::count());
    }

    /**
     * A complete cycle, listed out of order to show that each section places its own items.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function completeCycle(int $cycle): array
    {
        $question = [['prompt' => 'Which particle is negative?', 'options' => [['option' => 'Proton'], ['option' => 'Electron']], 'correct' => 1]];

        return [
            "cycle{$cycle}_post_test" => [['title' => "Cycle {$cycle} post-test", 'assessment_source' => 'native', 'questions' => $question]],
            "cycle{$cycle}_video" => [['title' => "Cycle {$cycle} video", 'video_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ']],
            "cycle{$cycle}_checkpoint" => [['title' => "Cycle {$cycle} check", 'questions' => $question]],
            "cycle{$cycle}_lesson" => [['title' => "Cycle {$cycle} reading", 'content' => 'A teaching example.']],
            "cycle{$cycle}_pre_test" => [['title' => "Cycle {$cycle} pre-test", 'assessment_source' => 'native', 'questions' => $question]],
        ];
    }

    private function actingAsTeacherInPanel(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'teacher']));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }
}
