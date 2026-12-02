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

/**
 * Tests for group pad deletion.
 *
 * @package    mod_etherpadlite
 * @category   test
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_etherpadlite;

use core\task\manager;
use mod_etherpadlite\api\client;
use mod_etherpadlite\observer\group as group_observer;
use mod_etherpadlite\task\delete_moodle_group_pad;

/**
 * Tests for group pad deletion.
 *
 * @package    mod_etherpadlite
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_deletion_test extends \advanced_testcase {
    /**
     * All combinations of deletion triggers and configured delays.
     *
     * @return array
     */
    public static function deletion_options(): array {
        $options = [
            'never' => [0, null],
            'now' => [1, 0],
            'one hour' => [2, HOURSECS],
            'twelve hours' => [3, 12 * HOURSECS],
            'twenty-four hours' => [4, DAYSECS],
        ];
        $cases = [];
        foreach (['group deletion', 'grouping unassignment', 'group mode disabled'] as $trigger) {
            foreach ($options as $name => [$setting, $delay]) {
                $cases["$trigger: $name"] = [$trigger, $setting, $delay];
            }
        }
        return $cases;
    }

    /**
     * Verify the actual queued task and execute it using the test client.
     *
     * @dataProvider deletion_options
     * @param string $trigger Event that schedules deletion
     * @param int $setting Configured deletion option
     * @param int|null $delay Expected delay, or null when deletion is disabled
     */
    public function test_deletion_scheduling_and_execution(string $trigger, int $setting, ?int $delay): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('deletemgrouppad', $setting, 'etherpadlite');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $grouping = $generator->create_grouping(['courseid' => $course->id]);
        $firstgroup = $generator->create_group(['courseid' => $course->id]);
        $group = $generator->create_group(['courseid' => $course->id]);
        groups_assign_grouping($grouping->id, $firstgroup->id);
        groups_assign_grouping($grouping->id, $group->id);
        $activity = $generator->create_module('etherpadlite', [
            'course' => $course->id,
            'groupmode' => SEPARATEGROUPS,
            'groupingid' => $grouping->id,
        ]);
        $cm = get_coursemodule_from_instance('etherpadlite', $activity->id, $course->id, false, MUST_EXIST);
        $mapping = $DB->get_record('etherpadlite_mgroups', [
            'padid' => $activity->id,
            'groupid' => $group->id,
        ], '*', MUST_EXIST);
        $firstmapping = $DB->get_record('etherpadlite_mgroups', [
            'padid' => $activity->id,
            'groupid' => $firstgroup->id,
        ], '*', MUST_EXIST);
        $before = time();

        if ($trigger === 'group deletion') {
            groups_delete_group($group->id);
        } else if ($trigger === 'grouping unassignment') {
            groups_unassign_grouping($grouping->id, $group->id);
        } else {
            set_coursemodule_groupmode($cm->id, NOGROUPS);
            $cm = get_coursemodule_from_id('etherpadlite', $cm->id, $course->id, false, MUST_EXIST);
            \core\event\course_module_updated::create_from_cm($cm)->trigger();
        }
        $after = time();

        $tasks = manager::get_adhoc_tasks(delete_moodle_group_pad::class);
        if ($delay === null) {
            $this->assertCount(0, $tasks);
            $this->assertTrue($DB->record_exists('etherpadlite_mgroups', ['id' => $mapping->id]));
            return;
        }

        $this->assertCount($trigger === 'group mode disabled' ? 2 : 1, $tasks);
        $target = null;
        foreach ($tasks as $task) {
            $data = $task->get_custom_data();
            $this->assertGreaterThanOrEqual($before + $delay, $task->get_next_run_time());
            $this->assertLessThanOrEqual($after + $delay, $task->get_next_run_time());
            if ($data->mgroupid == $group->id) {
                $target = $task;
            }
        }
        $this->assertNotNull($target);
        $data = $target->get_custom_data();
        $this->assertEquals($activity->id, $data->etherpadliteid);
        $this->assertEquals($mapping->id, $data->mrouppadid);
        $this->assertSame($activity->uri . $group->id, $data->paduri);

        $client = $this->getMockBuilder(client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['delete_pad'])
            ->getMock();
        $client->expects($this->once())
            ->method('delete_pad')
            ->with($activity->uri . $group->id)
            ->willReturn(true);
        $executable = $this->getMockBuilder(delete_moodle_group_pad::class)
            ->onlyMethods(['get_client'])
            ->getMock();
        $executable->method('get_client')->willReturn($client);
        $executable->set_custom_data($data);
        // Execute directly so delayed options do not require waiting for cron.
        $executable->execute();
        $this->assertFalse($DB->record_exists('etherpadlite_mgroups', ['id' => $mapping->id]));
        $this->assertTrue($DB->record_exists('etherpadlite_mgroups', ['id' => $firstmapping->id]));
    }

    /**
     * A task scheduled for immediate deletion can be executed by Moodle cron.
     */
    public function test_delete_now_runs_through_cron(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('deletemgrouppad', 1, 'etherpadlite');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $group = $generator->create_group(['courseid' => $course->id]);
        $activity = $generator->create_module('etherpadlite', [
            'course' => $course->id,
            'groupmode' => SEPARATEGROUPS,
        ]);
        $mapping = $DB->get_record('etherpadlite_mgroups', [
            'padid' => $activity->id,
            'groupid' => $group->id,
        ], '*', MUST_EXIST);
        groups_delete_group($group->id);

        $tasks = manager::get_adhoc_tasks(delete_moodle_group_pad::class);
        $this->assertCount(1, $tasks);
        $task = reset($tasks);
        $this->assertLessThanOrEqual(time(), $task->get_next_run_time());
        ob_start();
        try {
            \core\cron::run_adhoc_task($task->get_id());
        } finally {
            ob_end_clean();
        }

        $this->assertFalse($DB->record_exists('task_adhoc', ['id' => $task->get_id()]));
        $this->assertFalse($DB->record_exists('etherpadlite_mgroups', ['id' => $mapping->id]));
    }

    /**
     * A group still assigned to the activity must not have its pad deleted.
     */
    public function test_task_preserves_active_group_pad(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $grouping = $generator->create_grouping(['courseid' => $course->id]);
        $group = $generator->create_group(['courseid' => $course->id]);
        groups_assign_grouping($grouping->id, $group->id);
        $activity = $generator->create_module('etherpadlite', [
            'course' => $course->id,
            'groupmode' => SEPARATEGROUPS,
            'groupingid' => $grouping->id,
        ]);
        $mapping = $DB->get_record('etherpadlite_mgroups', [
            'padid' => $activity->id,
            'groupid' => $group->id,
        ], '*', MUST_EXIST);
        $task = $this->getMockBuilder(delete_moodle_group_pad::class)
            ->onlyMethods(['get_client'])
            ->getMock();
        $task->expects($this->never())->method('get_client');
        $task->set_custom_data([
            'paduri' => $activity->uri . $group->id,
            'etherpadliteid' => $activity->id,
            'mrouppadid' => $mapping->id,
            'mgroupid' => $group->id,
        ]);

        $task->execute();

        $this->assertTrue($DB->record_exists('etherpadlite_mgroups', ['id' => $mapping->id]));
    }
}
