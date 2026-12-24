<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace tool_bass\local;

use PHPUnit\Framework\Attributes\CoversClass;
use quizaccess_seb\seb_quiz_settings;
use quizaccess_seb\settings_provider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/../test_helper_trait.php');

/**
 * Planning and applying change requests: the bulk form, the planner and the applier together.
 *
 * @package    tool_bass
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(bulk_form::class)]
#[CoversClass(change_request::class)]
#[CoversClass(planner::class)]
#[CoversClass(applier::class)]
#[CoversClass(activity_plan::class)]
#[CoversClass(post_values::class)]
final class planner_test extends \advanced_testcase {
    use \tool_bass\test_helper_trait;

    /**
     * The applier refuses an outer transaction, which PHPUnit opens on PostgreSQL.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /**
     * Plan a request for some activities.
     *
     * @param bulk_form $form
     * @param \cm_info[] $cms
     * @return activity_plan[]
     */
    private function plan(bulk_form $form, array $cms): array {
        $course = $form->get_representative()->get_course();
        return (new planner())->plan(
            (int) $course->id,
            array_map(fn($cm) => (int) $cm->id, $cms),
            change_request::from_form($form),
            $form
        );
    }

    /**
     * Apply plans.
     *
     * @param activity_plan[] $plans
     * @return apply_result[]
     */
    private function apply(array $plans): array {
        $course = reset($plans)->get_cm()->get_course();
        return (new applier())->apply((int) $course->id, $plans);
    }

    /**
     * The bulk form offers the type's own settings in its own order and leaves out per-activity content.
     */
    public function test_form_offers_the_settings_of_the_edit_page(): void {
        $course = $this->create_bass_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $this->set_bass_page($course, 'quiz');
        $form = new bulk_form($this->bass_cm((int) $quiz->cmid), $this->bass_url($course, 'quiz'), null);
        $names = array_keys($form->get_settings());

        foreach (
            ['timelimit', 'attempts', 'grademethod', 'shuffleanswers', 'seb_requiresafeexambrowser', 'visible', 'groupmode',
                'gradepass', bulk_form::MAXGRADE, 'completion'] as $expected
        ) {
            $this->assertContains($expected, $names);
        }
        foreach (
            ['name', 'introeditor', 'timeopen', 'timeclose', 'cmidnumber', 'tags', 'filemanager_sebconfigfile',
                'availabilityconditionsjson'] as $excluded
        ) {
            $this->assertNotContains($excluded, $names);
        }
        // The order of the quiz form: timing before grade, grade before the review options, SEB before Common module settings.
        $this->assertLessThan(array_search('gradepass', $names), array_search('timelimit', $names));
        $this->assertLessThan(array_search('gradepass', $names), array_search(bulk_form::MAXGRADE, $names));
        $this->assertLessThan(array_search('duringoptionsgrp', $names), array_search('attempts', $names));
        $this->assertLessThan(array_search('visible', $names), array_search('seb_requiresafeexambrowser', $names));
        $this->assertTrue($form->get_settings()['completion']['completion']);
        $this->assertFalse($form->get_settings()['attempts']['completion']);

        $html = $form->render();
        $this->assertStringContainsString('name="' . bulk_form::CHANGE . '[timelimit]"', $html);
        $this->assertStringNotContainsString('name="timeopen[', $html);
        $this->assertStringNotContainsString('name="name"', $html);
    }

    /**
     * Safe Exam Browser set to "use an existing template" on several quizzes.
     */
    public function test_seb_template_on_several_quizzes(): void {
        $course = $this->create_bass_course();
        $template = $this->getDataGenerator()->get_plugin_generator('quizaccess_seb')->create_template(['name' => 'Exam room']);
        $quizzes = [];
        foreach ([10, 20, 15] as $grade) {
            $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'grade' => $grade]);
            $quizzes[] = $this->bass_cm((int) $quiz->cmid);
        }
        $this->set_bass_page($course, 'quiz');
        $form = $this->bass_form($quizzes[0], [
            'seb_requiresafeexambrowser' => settings_provider::USE_SEB_TEMPLATE,
            'seb_templateid' => $template->get('id'),
        ], ['seb_requiresafeexambrowser', 'seb_templateid']);

        $plans = $this->plan($form, $quizzes);
        $label = $form->get_settings()['seb_requiresafeexambrowser']['label'];
        foreach ($plans as $plan) {
            $this->assertSame([], $plan->get_errors());
            $this->assertTrue($plan->can_apply());
            $this->assertContains($label, array_column($plan->get_rows(), 'label'));
        }
        $results = $this->apply($plans);

        foreach ($quizzes as $cm) {
            $this->assertSame(apply_result::APPLIED, $results[$cm->id]->status, implode(' ', $results[$cm->id]->messages));
            $settings = seb_quiz_settings::get_record(['quizid' => $cm->instance]);
            $this->assertNotFalse($settings);
            $this->assertEquals(settings_provider::USE_SEB_TEMPLATE, $settings->get('requiresafeexambrowser'));
            $this->assertEquals($template->get('id'), $settings->get('templateid'));
            // The quiz now demands Safe Exam Browser.
            $quizobj = \mod_quiz\quiz_settings::create((int) $cm->instance);
            $this->assertContains('quizaccess_seb', $quizobj->get_access_manager(time())->get_active_rule_names());
        }
        // The grades were left alone.
        $this->assertEquals([10, 20, 15], array_map(fn($cm) => (float) $this->bass_grade_item($cm)->grademax, $quizzes));
    }

    /**
     * The bulk form posts the sesskey and the edit page's hidden fields, which core adds after the last section.
     */
    public function test_bulk_form_keeps_the_hidden_fields(): void {
        $course = $this->create_bass_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $this->set_bass_page($course, 'assign');
        $form = $this->bass_form($this->bass_cm((int) $assign->cmid), [], []);

        // The sesskey and the edit page's hidden fields are rendered, although core adds them after the
        // last section (tags or competencies on a standard site), which the bulk form drops.
        $html = $form->render();
        foreach (['sesskey', 'course', 'coursemodule', 'modulename'] as $hidden) {
            $this->assertMatchesRegularExpression('/<input[^>]*name="' . $hidden . '"/', $html, $hidden);
        }
    }

    /**
     * Safe Exam Browser settings are offered when a quiz has attempts; the preview refuses that quiz only.
     */
    public function test_seb_on_quizzes_with_attempts(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $course = $this->create_bass_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $template = $this->getDataGenerator()->get_plugin_generator('quizaccess_seb')->create_template(['name' => 'Exam room']);
        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        $quizzes = [];
        foreach ([true, false, false] as $attempted) {
            $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'sumgrades' => 1]);
            $question = $questiongenerator->create_question('truefalse', null, ['category' => $category->id]);
            quiz_add_quiz_question($question->id, $quiz);
            if ($attempted) {
                // As the student: the admin's attempt would be a preview, which locks nothing.
                $this->setUser($student);
                $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_attempt($quiz->id, $student->id);
                $this->setAdminUser();
            }
            $quizzes[] = $this->bass_cm((int) $quiz->cmid);
        }
        $this->assertTrue(settings_provider::is_seb_settings_locked($quizzes[0]->instance));
        $this->set_bass_page($course, 'quiz');
        $values = [
            'seb_requiresafeexambrowser' => settings_provider::USE_SEB_TEMPLATE,
            'seb_templateid' => $template->get('id'),
        ];
        $ticked = ['seb_requiresafeexambrowser', 'seb_templateid'];

        // A form built on the quiz with attempts offers its locked settings unlocked, without the lock notice.
        $lockedform = $this->bass_form($quizzes[0], $values, $ticked);
        $this->assertTrue($lockedform->has_setting('seb_requiresafeexambrowser'));
        $this->assertContains('seb_requiresafeexambrowser', $lockedform->get_unlocked());
        $this->assertFalse($lockedform->get_element('seb_requiresafeexambrowser')->isFrozen());
        $this->assertStringNotContainsString(get_string('settingsfrozen', 'quizaccess_seb'), $lockedform->render());

        // The page's form is built on the first quiz that locks nothing: the template choice is there too.
        $post = $values + [bulk_form::CHANGE => array_fill_keys($ticked, 1), bulk_form::MARKER => 1];
        $eligible = activity_lister::get_eligible((int) $course->id, 'quiz');
        $form = bulk_form::for_first($eligible, $this->bass_url($course, 'quiz'), $post);
        $this->assertEquals($quizzes[1]->id, $form->get_representative()->id);
        $this->assertSame([], $form->get_unlocked());
        $this->assertTrue($form->has_setting('seb_templateid'));

        // The preview says which quiz cannot take the change; the others can.
        $plans = $this->plan($form, $quizzes);
        $this->assertFalse($plans[$quizzes[0]->id]->can_apply());
        $this->assertStringContainsString(
            get_string('error_frozen', 'tool_bass'),
            implode(' ', $plans[$quizzes[0]->id]->get_errors())
        );
        $this->assertTrue($plans[$quizzes[1]->id]->can_apply(), implode(' ', $plans[$quizzes[1]->id]->get_errors()));
        $this->assertTrue($plans[$quizzes[2]->id]->can_apply(), implode(' ', $plans[$quizzes[2]->id]->get_errors()));
        $results = $this->apply($plans);

        $this->assertSame(apply_result::SKIPPED, $results[$quizzes[0]->id]->status);
        $this->assertFalse(seb_quiz_settings::get_record(['quizid' => $quizzes[0]->instance]));
        foreach ([1, 2] as $i) {
            $this->assertSame(apply_result::APPLIED, $results[$quizzes[$i]->id]->status);
            $settings = seb_quiz_settings::get_record(['quizid' => $quizzes[$i]->instance]);
            $this->assertEquals($template->get('id'), $settings->get('templateid'));
        }
    }

    /**
     * When every quiz has attempts, the form starts from a new quiz's, so the template choice is offered.
     */
    public function test_seb_template_offered_when_every_quiz_has_attempts(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $course = $this->create_bass_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $template = $this->getDataGenerator()->get_plugin_generator('quizaccess_seb')->create_template(['name' => 'Exam room']);
        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'sumgrades' => 1]);
        $question = $questiongenerator->create_question('truefalse', null, ['category' => $category->id]);
        quiz_add_quiz_question($question->id, $quiz);
        $this->setUser($student);
        $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_attempt($quiz->id, $student->id);
        $this->setAdminUser();
        $cm = $this->bass_cm((int) $quiz->cmid);
        $this->set_bass_page($course, 'quiz');

        // The quiz's own form has no template choice: SEB removes it once there are attempts.
        $this->assertFalse($this->bass_form($cm, [], [])->has_setting('seb_templateid'));

        $values = ['seb_requiresafeexambrowser' => settings_provider::USE_SEB_TEMPLATE, 'seb_templateid' => $template->get('id')];
        $post = $values + [bulk_form::CHANGE => ['seb_requiresafeexambrowser' => 1, 'seb_templateid' => 1], bulk_form::MARKER => 1];
        $eligible = activity_lister::get_eligible((int) $course->id, 'quiz');
        $form = bulk_form::for_first($eligible, $this->bass_url($course, 'quiz'), $post);
        $this->assertTrue($form->is_new());
        $this->assertSame([], $form->get_unlocked());
        $this->assertTrue($form->has_setting('seb_templateid'));
        $this->assertStringContainsString('Exam room', $form->render());

        // The quiz itself still cannot take the change, and the preview says so.
        $plans = $this->plan($form, [$cm]);
        $this->assertFalse($plans[$cm->id]->can_apply());
        $this->assertStringContainsString(get_string('error_frozen', 'tool_bass'), implode(' ', $plans[$cm->id]->get_errors()));
    }

    /**
     * Grade to pass as a percentage of each assignment's own maximum grade; unticked settings keep each activity's value.
     */
    public function test_gradepass_percent_and_unticked_settings(): void {
        global $DB;
        $course = $this->create_bass_course();
        $a1 = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'grade' => 100, 'maxattempts' => 2]);
        $a2 = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'grade' => 20, 'maxattempts' => 5]);
        $cms = [$this->bass_cm((int) $a1->cmid), $this->bass_cm((int) $a2->cmid)];
        $this->set_bass_page($course, 'assign');
        $form = $this->bass_form(
            $cms[0],
            ['gradepass' => '60'],
            ['gradepass'],
            [bulk_form::GRADEPASSTYPE => bulk_form::GRADEPASS_PERCENT]
        );

        $results = $this->apply($this->plan($form, $cms));

        $this->assertSame(apply_result::APPLIED, $results[$cms[0]->id]->status, implode(' ', $results[$cms[0]->id]->messages));
        $this->assertSame(apply_result::APPLIED, $results[$cms[1]->id]->status, implode(' ', $results[$cms[1]->id]->messages));
        $this->assertEquals(60.0, (float) $this->bass_grade_item($cms[0])->gradepass);
        $this->assertEquals(12.0, (float) $this->bass_grade_item($cms[1])->gradepass);
        $this->assertEquals(2, $DB->get_field('assign', 'maxattempts', ['id' => $a1->id]));
        $this->assertEquals(5, $DB->get_field('assign', 'maxattempts', ['id' => $a2->id]));
    }

    /**
     * Quiz maximum grade and a percentage grade to pass of the new maximum.
     */
    public function test_quiz_maxgrade_and_gradepass_percent(): void {
        global $DB;
        $course = $this->create_bass_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'grade' => 10]);
        $cm = $this->bass_cm((int) $quiz->cmid);
        $this->set_bass_page($course, 'quiz');
        $form = $this->bass_form(
            $cm,
            [bulk_form::MAXGRADE => '40', 'gradepass' => '50'],
            [bulk_form::MAXGRADE, 'gradepass'],
            [bulk_form::GRADEPASSTYPE => bulk_form::GRADEPASS_PERCENT]
        );

        $plans = $this->plan($form, [$cm]);
        $this->assertSame([], $plans[$cm->id]->get_errors());
        $results = $this->apply($plans);

        $this->assertSame(apply_result::APPLIED, $results[$cm->id]->status, implode(' ', $results[$cm->id]->messages));
        $this->assertEquals(40.0, (float) $DB->get_field('quiz', 'grade', ['id' => $quiz->id]));
        $this->assertEquals(40.0, (float) $this->bass_grade_item($cm)->grademax);
        $this->assertEquals(20.0, (float) $this->bass_grade_item($cm)->gradepass);
    }

    /**
     * Take mod/quiz:manage away from editing teachers in a context.
     *
     * @param \context $context
     */
    private function prohibit_quiz_manage(\context $context): void {
        global $DB;
        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/quiz:manage', CAP_PROHIBIT, $role, $context, true);
        accesslib_clear_all_caches_for_unit_testing();
    }

    /**
     * The maximum grade of a quiz changes only for a user with mod/quiz:manage on that quiz.
     */
    public function test_quiz_maxgrade_needs_the_quiz_permission(): void {
        global $DB;
        $course = $this->create_bass_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $allowed = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'grade' => 10]);
        $refused = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'grade' => 10]);
        $this->prohibit_quiz_manage(\context_module::instance($refused->cmid));
        $this->setUser($teacher);
        $cms = [$this->bass_cm((int) $allowed->cmid), $this->bass_cm((int) $refused->cmid)];
        $this->set_bass_page($course, 'quiz');
        $form = $this->bass_form($cms[0], [bulk_form::MAXGRADE => '40'], [bulk_form::MAXGRADE]);
        $this->assertTrue($form->has_setting(bulk_form::MAXGRADE));

        $plans = $this->plan($form, $cms);
        $results = $this->apply($plans);

        $this->assertEquals(10.0, (float) $DB->get_field('quiz', 'grade', ['id' => $refused->id]));
        $this->assertSame(apply_result::SKIPPED, $results[$cms[1]->id]->status);
        $this->assertSame([get_string('error_maxgradepermission', 'tool_bass')], $plans[$cms[1]->id]->get_errors());
        $this->assertSame(apply_result::APPLIED, $results[$cms[0]->id]->status, implode(' ', $results[$cms[0]->id]->messages));
        $this->assertEquals(40.0, (float) $DB->get_field('quiz', 'grade', ['id' => $allowed->id]));
    }

    /**
     * The permission is checked again when the plan is applied.
     */
    public function test_quiz_maxgrade_permission_is_checked_on_apply(): void {
        global $DB;
        $course = $this->create_bass_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'grade' => 10]);
        $this->setUser($teacher);
        $cm = $this->bass_cm((int) $quiz->cmid);
        $this->set_bass_page($course, 'quiz');
        $form = $this->bass_form($cm, [bulk_form::MAXGRADE => '40'], [bulk_form::MAXGRADE]);
        $plans = $this->plan($form, [$cm]);
        $this->assertTrue($plans[$cm->id]->can_apply(), implode(' ', $plans[$cm->id]->get_errors()));

        $this->prohibit_quiz_manage($cm->context);
        $results = $this->apply($plans);

        $this->assertEquals(10.0, (float) $DB->get_field('quiz', 'grade', ['id' => $quiz->id]));
        $this->assertSame(apply_result::FAILED, $results[$cm->id]->status);
    }

    /**
     * The maximum grade is not offered to a user who may not change it on any quiz of the course.
     */
    public function test_quiz_maxgrade_is_not_offered_without_the_quiz_permission(): void {
        $course = $this->create_bass_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $this->prohibit_quiz_manage(\context_course::instance($course->id));
        $this->setUser($teacher);
        $this->set_bass_page($course, 'quiz');

        $form = $this->bass_form($this->bass_cm((int) $quiz->cmid), [], []);

        $this->assertFalse($form->has_setting(bulk_form::MAXGRADE));
        $this->assertTrue($form->has_setting('gradepass'));
    }

    /**
     * The activity's own validation refuses a grade to pass above its maximum grade; nothing is written.
     */
    public function test_form_validation_refuses_per_activity(): void {
        $course = $this->create_bass_course();
        $a1 = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'grade' => 100]);
        $a2 = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'grade' => 20]);
        $cms = [$this->bass_cm((int) $a1->cmid), $this->bass_cm((int) $a2->cmid)];
        $this->set_bass_page($course, 'assign');
        $form = $this->bass_form($cms[0], ['gradepass' => '50'], ['gradepass']);

        $plans = $this->plan($form, $cms);
        $this->assertSame([], $plans[$cms[0]->id]->get_errors());
        $this->assertCount(1, $plans[$cms[1]->id]->get_errors());
        $this->assertStringContainsString(get_string('gradepass', 'grades'), $plans[$cms[1]->id]->get_errors()[0]);

        $results = $this->apply($plans);
        $this->assertSame(apply_result::APPLIED, $results[$cms[0]->id]->status);
        $this->assertSame(apply_result::SKIPPED, $results[$cms[1]->id]->status);
        $this->assertEquals(50.0, (float) $this->bass_grade_item($cms[0])->gradepass);
        $this->assertEquals(0.0, (float) $this->bass_grade_item($cms[1])->gradepass);
    }

    /**
     * An activity whose grade item is locked is skipped entirely.
     */
    public function test_locked_grade_item_is_skipped(): void {
        global $DB;
        $course = $this->create_bass_course();
        $a1 = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'maxattempts' => 2]);
        $cm = $this->bass_cm((int) $a1->cmid);
        $item = $this->bass_grade_item($cm);
        $item->set_locked(1);
        $this->set_bass_page($course, 'assign');
        $form = $this->bass_form($cm, ['maxattempts' => '4'], ['maxattempts']);

        $plans = $this->plan($form, [$cm]);
        $this->assertSame([get_string('error_gradelocked', 'tool_bass')], $plans[$cm->id]->get_errors());
        $results = $this->apply($plans);
        $this->assertSame(apply_result::SKIPPED, $results[$cm->id]->status);
        $this->assertEquals(2, $DB->get_field('assign', 'maxattempts', ['id' => $a1->id]));
    }

    /**
     * Ticked settings that already have the requested value: no change, nothing saved.
     */
    public function test_no_change(): void {
        global $DB;
        $course = $this->create_bass_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'printintro' => 1]);
        $cm = $this->bass_cm((int) $page->cmid);
        $revision = $DB->get_field('page', 'revision', ['id' => $page->id]);
        $this->set_bass_page($course, 'page');
        $form = $this->bass_form($cm, ['printintro' => '1'], ['printintro']);

        $plans = $this->plan($form, [$cm]);
        $this->assertFalse($plans[$cm->id]->has_changes());
        $results = $this->apply($plans);
        $this->assertSame(apply_result::NOCHANGE, $results[$cm->id]->status);
        $this->assertEquals($revision, $DB->get_field('page', 'revision', ['id' => $page->id]));
    }

    /**
     * Completion changes on an activity with completion data need a confirmation and recalculate completion.
     */
    public function test_completion_change_with_completion_data(): void {
        global $DB;
        $course = $this->create_bass_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id,
            'completion' => COMPLETION_TRACKING_MANUAL]);
        $cm = $this->bass_cm((int) $page->cmid);
        $completion = new \completion_info($course);
        $completion->update_state($cm, COMPLETION_COMPLETE, $student->id);
        $this->assertEquals(1, $completion->count_user_data($cm));
        $this->set_bass_page($course, 'page');
        $form = $this->bass_form($cm, ['completion' => (string) COMPLETION_TRACKING_NONE], ['completion']);

        $plans = $this->plan($form, [$cm]);
        $this->assertSame([], $plans[$cm->id]->get_errors());
        $this->assertTrue($plans[$cm->id]->needs_confirmation());
        $results = $this->apply($plans);

        $this->assertSame(apply_result::APPLIED, $results[$cm->id]->status, implode(' ', $results[$cm->id]->messages));
        $this->assertEquals(COMPLETION_TRACKING_NONE, $DB->get_field('course_modules', 'completion', ['id' => $cm->id]));
        $this->assertFalse($DB->record_exists('course_modules_completion', ['coursemoduleid' => $cm->id]));
    }

    /**
     * The fingerprint changes when an activity changes after the preview.
     */
    public function test_fingerprint_follows_the_activities(): void {
        global $DB;
        $course = $this->create_bass_course();
        $a1 = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'maxattempts' => 2]);
        $cm = $this->bass_cm((int) $a1->cmid);
        $this->set_bass_page($course, 'assign');
        $form = $this->bass_form($cm, ['maxattempts' => '4'], ['maxattempts']);
        $request = change_request::from_form($form);

        $first = planner::fingerprint($request, $this->plan($form, [$cm]));
        $this->assertSame($first, planner::fingerprint($request, $this->plan($form, [$cm])));
        $DB->set_field('assign', 'maxattempts', 3, ['id' => $a1->id]);
        $this->assertNotSame($first, planner::fingerprint($request, $this->plan($form, [$this->bass_cm((int) $a1->cmid)])));
    }

    /**
     * Posted ids of activities of another type, another course or not editable are dropped.
     */
    public function test_ineligible_ids_are_rejected(): void {
        $course = $this->create_bass_course();
        $other = $this->create_bass_course();
        $a1 = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $foreign = $this->getDataGenerator()->create_module('assign', ['course' => $other->id]);
        $cm = $this->bass_cm((int) $a1->cmid);
        $this->set_bass_page($course, 'assign');
        $form = $this->bass_form($cm, ['maxattempts' => '4'], ['maxattempts']);

        $planner = new planner();
        $plans = $planner->plan(
            (int) $course->id,
            [(int) $a1->cmid, (int) $page->cmid, (int) $foreign->cmid],
            change_request::from_form($form),
            $form
        );
        $this->assertSame([(int) $a1->cmid], array_keys($plans));
        $this->assertEqualsCanonicalizing([(int) $page->cmid, (int) $foreign->cmid], $planner->get_rejected_cmids());
    }
}
