<?php

namespace Tests\Feature;

use App\Filament\Resources\Programmes\Pages\EditProgramme;
use App\Models\Activity;
use App\Models\Attempt;
use App\Models\Completion;
use App\Models\Programme;
use App\Models\ReadingProgress;
use App\Models\User;
use App\Services\CycleProgress;
use App\Services\Learning;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class StartedActivityEditsTest extends TestCase
{
    use RefreshDatabase;

    private const QUESTIONS = [['prompt' => 'Which particle is negative?', 'options' => ['Proton', 'Electron'], 'correct' => 1]];

    /**
     * @return array{0: User, 1: User, 2: Programme, 3: Activity, 4: Activity, 5: Activity}
     */
    private function setUpProgramme(): array
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $student = User::factory()->create(['role' => 'student', 'teacher_id' => $teacher->id]);
        $programme = Programme::create(['teacher_id' => $teacher->id, 'title' => 'Synthetic module', 'cycle_workflow' => true]);
        $started = $programme->activities()->create(['title' => 'Started reading', 'type' => 'lesson', 'cycle' => 1, 'position' => 1200, 'content' => 'Original text.']);
        $untouched = $programme->activities()->create(['title' => 'Untouched reading', 'type' => 'lesson', 'cycle' => 2, 'position' => 2200, 'content' => 'Second cycle text.']);
        $quiz = $programme->activities()->create(['title' => 'Started quiz', 'type' => 'checkpoint', 'cycle' => 1, 'position' => 1300, 'questions' => self::QUESTIONS]);
        $programme->students()->attach($student);
        Completion::create(['user_id' => $student->id, 'activity_id' => $started->id, 'completed_at' => now()]);

        return [$teacher, $student, $programme, $started, $untouched, $quiz];
    }

    private function editPage(User $teacher, Programme $programme)
    {
        $this->actingAs($teacher);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return Livewire::test(EditProgramme::class, ['record' => $programme->id]);
    }

    public function test_unstarted_activity_and_programme_fields_save_without_confirmation(): void
    {
        [$teacher, , $programme, , $untouched] = $this->setUpProgramme();
        $this->editPage($teacher, $programme)
            ->set('data.title', 'Renamed programme')
            ->set('data.cycle2_lesson.record-'.$untouched->id.'.content', 'Revised second cycle text.')
            ->call('save')->assertHasNoFormErrors()->assertActionNotMounted('confirmStartedEdits');
        $this->assertSame('Renamed programme', $programme->fresh()->title);
        $this->assertSame('Revised second cycle text.', $untouched->fresh()->content);
    }

    public function test_started_activity_edit_needs_confirmation_and_cancel_saves_nothing(): void
    {
        [$teacher, , $programme, $started] = $this->setUpProgramme();
        $page = $this->editPage($teacher, $programme)
            ->set('data.cycle1_lesson.record-'.$started->id.'.content', 'Changed text.')
            ->call('save')->assertActionMounted('confirmStartedEdits');
        $this->assertSame('Original text.', $started->fresh()->content);
        $page->unmountAction();
        $this->assertSame('Original text.', $started->fresh()->content);
        $page->call('save')->assertActionMounted('confirmStartedEdits')->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame('Changed text.', $started->fresh()->content);
        $this->assertSame(1, Completion::count());
    }

    public function test_editing_a_started_quiz_through_the_real_form_asks_then_clears_unsubmitted_answers(): void
    {
        [$teacher, $student, $programme, , , $quiz] = $this->setUpProgramme();
        $draft = Attempt::create(['user_id' => $student->id, 'activity_id' => $quiz->id, 'answers' => [0], 'started_at' => now(), 'saved_at' => now()]);
        $path = 'data.cycle1_checkpoint.record-'.$quiz->id.'.questions';
        $page = $this->editPage($teacher, $programme);
        $questions = $page->get($path);
        $this->assertTrue(Str::isUuid((string) array_key_first($questions)), 'The form keys questions by UUID.');
        $page->set($path.'.'.array_key_first($questions).'.prompt', 'Which particle carries a negative charge?')
            ->call('save')->assertActionMounted('confirmStartedEdits');
        $html = $page->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('Started quiz', $html);
        $this->assertStringContainsString('1 student with work', $html);
        $this->assertStringContainsString('unsubmitted answers (1) are cleared', $html);
        $this->assertSame(self::QUESTIONS, $quiz->fresh()->questions);
        $this->assertSame([0], $draft->fresh()->answers);

        $page->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame('Which particle carries a negative charge?', $quiz->fresh()->questions[0]['prompt']);
        $this->assertSame(['Proton', 'Electron'], $quiz->fresh()->questions[0]['options']);
        $this->assertSame(1, $quiz->fresh()->questions[0]['correct'] + 0);
        $this->assertSame([], $draft->fresh()->answers);
    }

    public function test_adding_an_activity_to_a_stage_with_completions_needs_confirmation(): void
    {
        [$teacher, $student, $programme, , , $quiz] = $this->setUpProgramme();
        Attempt::create(['user_id' => $student->id, 'activity_id' => $quiz->id, 'answers' => [1], 'score' => 100, 'started_at' => now(), 'submitted_at' => now()]);
        $page = $this->editPage($teacher, $programme);
        $page->set('data.cycle1_lesson.'.Str::uuid(), ['title' => 'Added reading', 'content' => 'New required reading.'])
            ->call('save')->assertActionMounted('confirmStartedEdits');
        $this->assertSame(0, $programme->activities()->where('title', 'Added reading')->count());
        $html = $page->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('1 student finished the Module in Cycle 1', $html);
        $this->assertStringContainsString('have not entered Cycle 2 yet will have to complete the new activity first', $html);
        $this->assertStringContainsString('already working in Cycle 2 are not blocked', $html);

        $page->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame(1, $programme->activities()->where('title', 'Added reading')->count());
    }

    public function test_the_model_rejects_an_addition_to_a_completed_stage_without_acknowledgement(): void
    {
        [, , $programme] = $this->setUpProgramme();
        $attributes = ['title' => 'Late reading', 'type' => 'lesson', 'cycle' => 1, 'position' => 1250, 'content' => 'Text.'];
        try {
            $programme->activities()->create($attributes);
            $this->fail('A stage with completions must not take a silent addition.');
        } catch (ValidationException) {
        }
        $this->assertSame(0, $programme->activities()->where('title', 'Late reading')->count());
        Activity::acknowledgingStartedEdits([], fn () => $programme->activities()->create($attributes), ['1:module']);
        $this->assertSame(1, $programme->activities()->where('title', 'Late reading')->count());
    }

    public function test_adding_an_activity_to_a_stage_without_completions_saves_without_a_prompt(): void
    {
        [$teacher, , $programme] = $this->setUpProgramme();
        $this->editPage($teacher, $programme)
            ->set('data.cycle2_lesson.'.Str::uuid(), ['title' => 'Cycle 2 extra reading', 'content' => 'Extra.'])
            ->call('save')->assertHasNoFormErrors()->assertActionNotMounted('confirmStartedEdits');
        $this->assertSame(1, $programme->activities()->where('title', 'Cycle 2 extra reading')->count());
    }

    public function test_the_confirmation_cannot_be_forged_from_the_browser(): void
    {
        [$teacher, , $programme, $started] = $this->setUpProgramme();
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $this->editPage($teacher, $programme)->set('confirmedActivityIds', [$started->id]);
    }

    public function test_model_rejects_started_changes_without_acknowledgement_and_the_scope_does_not_leak(): void
    {
        [, , , $started, $untouched] = $this->setUpProgramme();
        $untouched->update(['content' => 'Free edit.']);
        $caught = false;
        try {
            $started->update(['content' => 'Silent change.']);
        } catch (ValidationException) {
            $caught = true;
        }
        $this->assertTrue($caught);
        Activity::acknowledgingStartedEdits([$started->id], fn () => $started->update(['content' => 'Confirmed change.']));
        $this->assertSame('Confirmed change.', $started->fresh()->content);
        $this->expectException(ValidationException::class);
        $started->update(['content' => 'Another silent change.']);
    }

    public function test_changing_questions_clears_unsubmitted_answers_and_keeps_submitted_ones(): void
    {
        [, $student, $programme, , , $quiz] = $this->setUpProgramme();
        $other = User::factory()->create(['role' => 'student', 'teacher_id' => $programme->teacher_id]);
        $draft = Attempt::create(['user_id' => $student->id, 'activity_id' => $quiz->id, 'answers' => [0], 'started_at' => now(), 'saved_at' => now()]);
        $done = Attempt::create(['user_id' => $other->id, 'activity_id' => $quiz->id, 'answers' => [1], 'score' => 100, 'started_at' => now(), 'submitted_at' => now()]);
        Activity::acknowledgingStartedEdits([$quiz->id], fn () => $quiz->update(['questions' => [['prompt' => 'Replacement?', 'options' => ['A', 'B', 'C'], 'correct' => 2]]]));
        $this->assertSame([], $draft->fresh()->answers);
        $this->assertNull($draft->fresh()->saved_at);
        $this->assertSame([1], $done->fresh()->answers);
        $this->assertSame(100, $done->fresh()->score);
        $this->assertSame(2, Attempt::count());
    }

    public function test_student_with_reading_saved_on_old_content_continues_at_the_new_version(): void
    {
        [, $student, $programme, $started] = $this->setUpProgramme();
        $programme->update(['published' => true]);
        $url = '/learn/activities/'.$started->id.'/reading';
        $this->actingAs($student)->postJson($url, ['version' => $started->contentVersion(), 'position' => 80])->assertOk();
        Activity::acknowledgingStartedEdits([$started->id], fn () => $started->update(['content' => 'Brand new text.']));
        $started->refresh();
        $this->get('/learn/activities/'.$started->id)->assertOk()->assertViewHas('reading', null);
        $this->postJson($url, ['version' => $started->contentVersion(), 'position' => 15])->assertOk()->assertJsonPath('progress', 15)->assertJsonPath('furthest_position', 15);
        $this->assertSame(1, ReadingProgress::count());
        $this->assertSame($started->contentVersion(), ReadingProgress::first()->content_version);
        $this->assertSame(1, Completion::count());
    }

    public function test_deleting_a_started_activity_is_blocked_with_a_clear_message(): void
    {
        [$teacher, , $programme, $started] = $this->setUpProgramme();
        try {
            $started->delete();
            $this->fail('Deleting started work must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('has student work, so it cannot be removed', $exception->errors()['activity'][0]);
        }
        $page = $this->editPage($teacher, $programme);
        $page->set('data.cycle1_lesson', []);
        try {
            $page->call('save');
        } catch (ValidationException) {
        }
        $this->assertNotNull(Activity::find($started->id));
        $this->expectException(ValidationException::class);
        $programme->delete();
    }

    public function test_foreign_teacher_cannot_open_or_save_the_edit_page(): void
    {
        [, , $programme] = $this->setUpProgramme();
        $this->actingAs(User::factory()->create(['role' => 'teacher']))->get('/teacher/programmes/'.$programme->id.'/edit')->assertNotFound();
    }

    /**
     * @return array{0: User, 1: Programme, 2: User}
     */
    private function twoCycles(): array
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $programme = Programme::create(['teacher_id' => $teacher->id, 'title' => 'Two cycles', 'cycle_workflow' => true]);
        foreach ([1, 2] as $cycle) {
            foreach (['pre_test', 'lesson', 'video', 'post_test'] as $index => $type) {
                $programme->activities()->create(['title' => "C$cycle $type", 'cycle' => $cycle, 'type' => $type, 'position' => $cycle * 1000 + $index,
                    'content' => $type === 'lesson' ? 'Reading' : null, 'video_url' => $type === 'video' ? 'https://example.test/v' : null,
                    'questions' => in_array($type, ['pre_test', 'post_test']) ? self::QUESTIONS : null]);
            }
        }
        $programme->update(['published' => true]);
        $student = User::factory()->create(['role' => 'student', 'teacher_id' => $teacher->id]);
        $programme->students()->attach($student);

        return [$teacher, $programme->fresh('activities'), $student];
    }

    private function finishCycle(User $student, $activities): void
    {
        foreach ($activities as $activity) {
            if (in_array($activity->type, ['lesson', 'video'])) {
                Completion::create(['user_id' => $student->id, 'activity_id' => $activity->id, 'completed_at' => now()]);
            } else {
                Attempt::create(['user_id' => $student->id, 'activity_id' => $activity->id, 'answers' => [1], 'score' => 100, 'started_at' => now(), 'submitted_at' => now()]);
            }
        }
    }

    public function test_an_activity_with_recorded_work_never_becomes_locked_for_that_student(): void
    {
        [, $programme, $student] = $this->twoCycles();
        $this->finishCycle($student, $programme->activities->where('cycle', 1)->where('type', 'pre_test'));
        $lesson = $programme->activities->where('cycle', 1)->where('type', 'lesson')->first();
        ReadingProgress::create(['user_id' => $student->id, 'activity_id' => $lesson->id, 'content_version' => $lesson->contentVersion(), 'position' => 10, 'furthest_position' => 10, 'saved_at' => now()]);
        $newcomer = User::factory()->create(['role' => 'student', 'teacher_id' => $programme->teacher_id]);
        $programme->students()->attach($newcomer);
        $this->finishCycle($newcomer, $programme->activities->where('cycle', 1)->where('type', 'pre_test'));
        Activity::acknowledgingStartedEdits([], fn () => $programme->activities()->create(['title' => 'Added pre-test', 'cycle' => 1, 'type' => 'pre_test', 'position' => 1101, 'questions' => self::QUESTIONS]), ['1:pre_test']);
        $this->actingAs($student)->get('/learn/activities/'.$lesson->id)->assertOk();
        $this->actingAs($newcomer)->get('/learn/activities/'.$lesson->id)->assertForbidden();
    }

    public function test_new_cycle_one_activity_blocks_students_who_have_not_entered_cycle_two_only(): void
    {
        [$teacher, $programme, $inside] = $this->twoCycles();
        $waiting = User::factory()->create(['role' => 'student', 'teacher_id' => $teacher->id]);
        $programme->students()->attach($waiting);
        foreach ([$inside, $waiting] as $student) {
            $this->finishCycle($student, $programme->activities->where('cycle', 1));
        }
        app(CycleProgress::class)->release($teacher, $programme);
        $second = $programme->activities->where('cycle', 2)->where('type', 'pre_test')->first();
        $this->actingAs($inside)->get('/learn/activities/'.$second->id)->assertOk();
        Activity::acknowledgingStartedEdits([], fn () => $programme->activities()->create(['title' => 'Added lesson', 'cycle' => 1, 'type' => 'lesson', 'position' => 1250, 'content' => 'New required reading.']), ['1:module']);
        $this->actingAs($inside)->get('/learn/activities/'.$second->id)->assertOk();
        $this->actingAs($waiting)->get('/learn/activities/'.$second->id)->assertForbidden();
        $this->assertNotContains($second->id, app(Learning::class)->completedIds($waiting));
    }

    public function test_a_quiz_page_opened_before_a_question_change_cannot_save_or_submit(): void
    {
        [, $student, $programme, $started, , $quiz] = $this->setUpProgramme();
        $programme->update(['published' => true, 'cycle_workflow' => false]);
        $this->actingAs($student)->get('/learn/activities/'.$quiz->id)->assertOk()->assertSee('name="questions_version" value="'.$quiz->questionsVersion().'"', false);
        $staleVersion = $quiz->questionsVersion();
        Activity::acknowledgingStartedEdits([$quiz->id], fn () => $quiz->update(['questions' => [['prompt' => 'Replacement?', 'options' => ['A', 'B', 'C'], 'correct' => 2]]]));
        $quiz->refresh();

        $this->postJson('/learn/activities/'.$quiz->id.'/save', ['answers' => [0], 'questions_version' => $staleVersion])
            ->assertStatus(409)->assertJsonPath('message', fn ($message) => str_contains($message, 'changed the questions'));
        $this->post('/learn/activities/'.$quiz->id.'/submit', ['answers' => [0], 'questions_version' => $staleVersion])->assertStatus(409);
        $this->post('/learn/activities/'.$quiz->id.'/submit', ['answers' => [0]])->assertSessionHasErrors('questions_version');
        $this->assertNull(Attempt::where('activity_id', $quiz->id)->first()->submitted_at);
        $this->assertNull(Attempt::where('activity_id', $quiz->id)->first()->score);
        $this->assertSame([], Attempt::where('activity_id', $quiz->id)->first()->answers);

        $this->post('/learn/activities/'.$quiz->id.'/submit', ['answers' => [2], 'questions_version' => $quiz->questionsVersion()])->assertRedirect();
        $this->assertSame(100, Attempt::where('activity_id', $quiz->id)->first()->score);
    }

    public function test_a_google_form_short_link_counts_as_a_change_on_the_page(): void
    {
        [$teacher, $student, $programme] = $this->setUpProgramme();
        $form = $programme->activities()->create(['title' => 'Form pre-test', 'type' => 'pre_test', 'cycle' => 2, 'position' => 2100, 'assessment_source' => 'google_forms', 'google_form_url' => 'https://docs.google.com/forms/d/e/synthetic/viewform']);
        Completion::create(['user_id' => $student->id, 'activity_id' => $form->id, 'completed_at' => now()]);
        $this->editPage($teacher, $programme)
            ->set('data.cycle2_pre_test.record-'.$form->id.'.google_form_url', 'https://forms.gle/Synthetic1')
            ->call('save')->assertActionMounted('confirmStartedEdits');
    }
}
