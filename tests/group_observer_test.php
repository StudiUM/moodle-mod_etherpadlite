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
 * Tests for group event observers.
 *
 * @package    mod_etherpadlite
 * @category   test
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_etherpadlite;

use core\event\grouping_group_assigned;
use mod_etherpadlite\api\client;
use mod_etherpadlite\observer\group as group_observer;
use mod_etherpadlite\task\delete_moodle_group_pad;

/**
 * Tests for group event observers.
 *
 * @package    mod_etherpadlite
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_observer_test extends \advanced_testcase {
    /**
     * Assigned groups must use the group ID, not the grouping ID, in their pad names.
     *
     * @covers \mod_etherpadlite\observer\group::grouping_group_assigned
     */
    public function test_grouping_assignment_creates_pad_for_each_group(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('padname', 'testpad', 'etherpadlite');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $grouping = $generator->create_grouping(['courseid' => $course->id]);
        $othergrouping = $generator->create_grouping(['courseid' => $course->id]);

        $groups = [];
        while (count($groups) < 2) {
            $group = $generator->create_group(['courseid' => $course->id]);
            if ($group->id != $grouping->id) {
                $groups[] = $group;
            }
        }

        $activity = $generator->create_module('etherpadlite', [
            'course' => $course->id,
            'groupmode' => SEPARATEGROUPS,
            'groupingid' => $grouping->id,
        ]);
        $epgroupid = explode('$', $activity->uri)[0];
        $expectednames = ['testpad' . $groups[0]->id, 'testpad' . $groups[1]->id];
        $actualnames = [];
        $client = $this->getMockBuilder(client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create_group_pad'])
            ->getMock();
        $client->expects($this->exactly(2))
            ->method('create_group_pad')
            ->willReturnCallback(function($actualgroupid, $padname) use ($epgroupid, &$actualnames) {
                $this->assertSame($epgroupid, $actualgroupid);
                $actualnames[] = $padname;
                return $actualgroupid . '$' . $padname;
            });

        foreach ($groups as $group) {
            $event = grouping_group_assigned::create([
                'context' => \context_course::instance($course->id),
                'objectid' => $grouping->id,
                'other' => ['groupid' => $group->id],
            ]);
            group_observer::grouping_group_assigned($event, $client);
            $this->assertTrue($DB->record_exists('etherpadlite_mgroups', [
                'padid' => $activity->id,
                'groupid' => $group->id,
            ]));
        }

        $event = grouping_group_assigned::create([
            'context' => \context_course::instance($course->id),
            'objectid' => $othergrouping->id,
            'other' => ['groupid' => $groups[0]->id],
        ]);
        group_observer::grouping_group_assigned($event, $client);
        $this->assertSame($expectednames, $actualnames);
    }

    /**
     * Moodle's assignment event is connected to the plugin observer.
     *
     * @covers \mod_etherpadlite\observer\group::grouping_group_assigned
     */
    public function test_grouping_assignment_event_creates_mapping(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $grouping = $generator->create_grouping(['courseid' => $course->id]);
        $group = $generator->create_group(['courseid' => $course->id]);
        $activity = $generator->create_module('etherpadlite', [
            'course' => $course->id,
            'groupmode' => SEPARATEGROUPS,
            'groupingid' => $grouping->id,
        ]);

        groups_assign_grouping($grouping->id, $group->id);

        $this->assertTrue($DB->record_exists('etherpadlite_mgroups', [
            'padid' => $activity->id,
            'groupid' => $group->id,
        ]));
    }

    /**
     * Unassigning a group schedules deletion of the pad identified by that group.
     *
     * @covers \mod_etherpadlite\observer\group::grouping_group_unassigned
     */
    public function test_grouping_unassignment_schedules_group_pad_deletion(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('deletemgrouppad', 2, 'etherpadlite');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $grouping = $generator->create_grouping(['courseid' => $course->id]);
        do {
            $group = $generator->create_group(['courseid' => $course->id]);
        } while ($group->id == $grouping->id);
        $activity = $generator->create_module('etherpadlite', [
            'course' => $course->id,
            'groupmode' => SEPARATEGROUPS,
            'groupingid' => $grouping->id,
        ]);
        groups_assign_grouping($grouping->id, $group->id);

        groups_unassign_grouping($grouping->id, $group->id);

        $tasks = \core\task\manager::get_adhoc_tasks(delete_moodle_group_pad::class);
        $this->assertCount(1, $tasks);
        $data = reset($tasks)->get_custom_data();
        $this->assertSame($activity->uri . $group->id, $data->paduri);
        $this->assertEquals($activity->id, $data->etherpadliteid);
        $this->assertEquals($group->id, $data->mgroupid);
    }
}
