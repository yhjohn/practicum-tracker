<?php

namespace Tests\Feature;

use App\Enums\LogBookActivity;
use App\Exports\LogBookExport;
use App\Filament\Resources\LogBookEntries\Pages\ManageLogBookEntries;
use App\Filament\Widgets\PracticumProgressOverview;
use App\Models\Client;
use App\Models\Group;
use App\Models\GroupCounsellingLog;
use App\Models\IndividualCounsellingLog;
use App\Models\LogBookEntry;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class LogBookTest extends TestCase
{
    use RefreshDatabase;

    public function test_individual_log_is_mirrored_into_the_log_book_and_kept_in_sync(): void
    {
        $client = Client::factory()->create(['name' => 'Jane', 'client_code' => 'J01']);
        $log = IndividualCounsellingLog::create([
            'client_id' => $client->id,
            'session_date' => '2026-09-21',
            'start_time' => '09:00',
            'duration_hours' => 1.5,
            'session_number' => 2,
            'place' => 'Open University Malaysia',
        ]);

        $entry = LogBookEntry::where('activity', LogBookActivity::IndividualCounselling)->sole();

        $this->assertSame('Open University Malaysia', $entry->location);
        $this->assertSame('Home, PJ', LogBookEntry::where('activity', LogBookActivity::ManagementAndAdministration)->sole()->location);

        $this->assertSame(2, $entry->week);
        $this->assertSame('J01', $entry->client_code);
        $this->assertSame('09:00 – 10:30', $entry->timeRange());
        $this->assertFalse($entry->isManual());

        $log->update(['duration_hours' => 2, 'session_date' => '2026-09-13', 'place' => 'Client home']);

        $this->assertCount(2, LogBookEntry::all());
        $this->assertSame(1, $entry->refresh()->week);
        $this->assertSame('Client home', $entry->location);
        $this->assertEquals(2, $entry->duration_hours);

        $log->delete();

        $this->assertCount(0, LogBookEntry::all());
    }

    public function test_each_counselling_log_adds_one_hour_of_administration_ending_when_the_report_is_written(): void
    {
        $individual = IndividualCounsellingLog::create([
            'client_id' => Client::factory()->create(['name' => 'Jane'])->id,
            'session_date' => '2026-09-21',
            'start_time' => '09:00',
            'duration_hours' => 1.5,
            'written_at' => '2026-09-21 16:00',
        ]);
        GroupCounsellingLog::factory()->create(['session_date' => '2026-09-22', 'start_time' => '14:00', 'duration_hours' => 2, 'written_at' => '2026-09-23 08:30']);

        $admin = LogBookEntry::where('activity', LogBookActivity::ManagementAndAdministration)->orderBy('session_date')->get();

        $this->assertCount(2, $admin);
        $this->assertSame('2026-09-21', $admin[0]->session_date->toDateString());
        $this->assertSame('15:00 – 16:00', $admin[0]->timeRange());
        $this->assertSame('Administration – Case Report Writing Individual Counselling', $admin[0]->description);
        $this->assertStringStartsWith('Administration – Case Report Writing Group Counselling – Session ', $admin[1]->description);
        $this->assertSame('2026-09-23', $admin[1]->session_date->toDateString());
        $this->assertSame('07:30 – 08:30', $admin[1]->timeRange());
        $this->assertFalse($admin[0]->isManual());

        $individual->update(['session_date' => '2026-09-23', 'start_time' => '10:00', 'duration_hours' => 3, 'written_at' => '2026-09-23 18:15']);

        $this->assertSame('17:15 – 18:15', $admin[0]->refresh()->timeRange());
        $this->assertSame('2026-09-23', $admin[0]->session_date->toDateString());
        $this->assertCount(4, LogBookEntry::all());

        $individual->update(['session_date' => null]);

        $this->assertCount(2, LogBookEntry::all());
    }

    public function test_individual_administration_entry_names_the_case_report_and_session_number(): void
    {
        IndividualCounsellingLog::create([
            'client_id' => Client::factory()->create()->id,
            'session_date' => '2026-09-21',
            'session_number' => 3,
            'written_at' => '2026-09-21 16:00',
        ]);

        $admin = LogBookEntry::where('activity', LogBookActivity::ManagementAndAdministration)->sole();

        $this->assertSame('Administration – Case Report Writing Individual Counselling – Session 3', $admin->description);
    }

    public function test_group_administration_entry_names_the_case_report_and_session_number(): void
    {
        GroupCounsellingLog::factory()->create([
            'session_date' => '2026-09-22',
            'session_number' => 2,
            'session_theme' => 'Coping',
            'written_at' => '2026-09-23 08:30',
        ]);

        $admin = LogBookEntry::where('activity', LogBookActivity::ManagementAndAdministration)->sole();

        $this->assertSame('Administration – Case Report Writing Group Counselling – Session 2', $admin->description);
    }

    public function test_log_without_a_session_date_has_no_log_book_entry(): void
    {
        IndividualCounsellingLog::create(['client_id' => Client::factory()->create()->id]);

        $this->assertCount(0, LogBookEntry::all());
    }

    public function test_group_log_is_mirrored_with_the_attended_member_count(): void
    {
        $group = Group::factory()->create(['name' => 'GRP-A']);
        GroupCounsellingLog::factory()->create([
            'group_id' => $group->id,
            'session_date' => '2026-09-14',
            'duration_hours' => 2,
            'members' => [['client_id' => 1, 'attended' => true], ['client_id' => 2, 'attended' => false]],
        ]);

        $entry = LogBookEntry::where('activity', LogBookActivity::GroupCounselling)->sole();

        $this->assertSame('GRP-A', $entry->client_code);
        $this->assertSame(1, $entry->number_of_clients);
    }

    public function test_a_manual_activity_can_be_added_by_week_and_date(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageLogBookEntries::class)
            ->callAction('create', [
                'session_date' => '2026-09-22',
                'activity' => LogBookActivity::GuidanceActivities->value,
                'duration_hours' => 2,
                'description' => 'Prepared case notes',
            ])
            ->assertHasNoFormErrors();

        $entry = LogBookEntry::sole();

        $this->assertTrue($entry->isManual());
        $this->assertSame(2, $entry->week);
    }

    public function test_choosing_a_week_fills_in_that_weeks_start_date(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageLogBookEntries::class)
            ->mountAction('create')
            ->fillForm(['week' => 3])
            ->assertSchemaStateSet(['session_date' => '2026-09-27']);
    }

    public function test_the_week_filter_only_lists_entries_from_that_week(): void
    {
        $this->actingAs(User::factory()->create());
        $week1 = LogBookEntry::factory()->create(['session_date' => '2026-09-15']);
        $week2 = LogBookEntry::factory()->create(['session_date' => '2026-09-21']);

        Livewire::test(ManageLogBookEntries::class)
            ->filterTable('week', 2)
            ->assertCanSeeTableRecords([$week2])
            ->assertCanNotSeeTableRecords([$week1]);
    }

    public function test_only_manual_entries_can_be_edited_or_deleted(): void
    {
        $this->actingAs(User::factory()->create());
        IndividualCounsellingLog::create(['client_id' => Client::factory()->create()->id, 'session_date' => '2026-09-15']);
        $mirrored = LogBookEntry::first();
        $manual = LogBookEntry::factory()->create();

        Livewire::test(ManageLogBookEntries::class)
            ->assertActionHidden(TestAction::make('edit')->table($mirrored))
            ->assertActionHidden(TestAction::make('delete')->table($mirrored))
            ->assertActionVisible(TestAction::make('edit')->table($manual))
            ->assertActionVisible(TestAction::make('delete')->table($manual));
    }

    public function test_export_fills_the_template_and_keeps_its_formulas(): void
    {
        Storage::fake('local');
        config(['practicum.student.name' => 'Student Name']);
        $client = Client::factory()->create(['name' => 'Jane', 'client_code' => 'J01']);
        IndividualCounsellingLog::create([
            'client_id' => $client->id, 'session_date' => '2026-09-21', 'start_time' => '09:00', 'duration_hours' => 1.5, 'place' => 'Open University Malaysia',
        ]);
        LogBookEntry::factory()->create([
            'session_date' => '2026-09-15', 'activity' => LogBookActivity::Supervision, 'duration_hours' => 2, 'description' => 'Peer supervision',
        ]);

        Excel::store(new LogBookExport, 'log.xlsx', 'local');

        $book = IOFactory::load(Storage::disk('local')->path('log.xlsx'));

        $this->assertSame('Student Name', $book->getSheetByName('COVER')->getCell('C7')->getValue());
        $this->assertSame('J01', $book->getSheetByName('CLIENT TRACKER')->getCell('B5')->getValue());

        $week1 = $book->getSheetByName('W01');
        $this->assertSame('Location', $week1->getCell('D4')->getValue());
        $this->assertSame('Peer supervision', $week1->getCell('E5')->getValue());
        $this->assertSame('Supervision', $week1->getCell('F5')->getValue());
        $this->assertEquals(2, $week1->getCell('I5')->getValue());
        $this->assertNull($week1->getCell('E6')->getValue());
        $this->assertNull($week1->getCell('A35')->getValue());
        $this->assertSame([], array_filter(array_keys($week1->getMergeCells()), fn (string $range): bool => (int) preg_replace('/^[A-Z]+(\d+).*/', '$1', $range) > 33));

        $week2 = $book->getSheetByName('W02');
        $this->assertSame('Individual counselling', $week2->getCell('E5')->getValue());
        $this->assertSame('09:00 – 10:30', $week2->getCell('C5')->getValue());
        $this->assertSame('Open University Malaysia', $week2->getCell('D5')->getValue());
        $this->assertSame('J01', $week2->getCell('G5')->getValue());
        $this->assertSame('Home, PJ', $week2->getCell('D6')->getValue());
        $this->assertStringStartsWith('=SUMIF', $week2->getCell('H23')->getValue());
        $this->assertSame("='W02'!H23", $book->getSheetByName('SUMMARY')->getCell('D8')->getValue());
        $this->assertStringContainsString('W02', $book->getSheetByName('SUMMARY')->getCell('D8')->getValue());
    }

    public function test_export_warns_about_entries_outside_the_practicum_weeks(): void
    {
        LogBookEntry::factory()->create(['session_date' => '2026-09-01']);

        $this->assertStringContainsString('1 entries fall outside', implode(' ', (new LogBookExport)->warnings()));
    }

    public function test_export_adds_rows_for_a_busy_week_and_keeps_the_totals_covering_them(): void
    {
        Storage::fake('local');
        LogBookEntry::factory()->count(20)->create([
            'session_date' => '2026-09-21', 'activity' => LogBookActivity::Supervision, 'duration_hours' => 1,
        ]);

        Excel::store(new LogBookExport, 'log.xlsx', 'local');

        $book = IOFactory::load(Storage::disk('local')->path('log.xlsx'));
        $week2 = $book->getSheetByName('W02');

        $this->assertSame([], (new LogBookExport)->warnings());
        $this->assertSame(20, $week2->getCell('A24')->getValue());
        $this->assertSame('Supervision', $week2->getCell('F24')->getValue());
        $this->assertNull($week2->getCell('F25')->getValue());
        $this->assertSame('=SUMIF($F$5:$F$24,"Supervision",$I$5:$I$24)', $week2->getCell('H33')->getValue());
        $this->assertEquals(20, $week2->getCell('H33')->getCalculatedValue());
        $this->assertSame("='W02'!H33", $book->getSheetByName('SUMMARY')->getCell('I8')->getValue());
        $this->assertSame('F5:F24', array_key_first($week2->getDataValidationCollection()));
        $this->assertSame("='W01'!H28", $book->getSheetByName('SUMMARY')->getCell('I7')->getValue());
    }

    public function test_export_client_tracker_grows_for_more_clients_and_sessions_than_the_template(): void
    {
        Storage::fake('local');
        $clients = Client::factory()->count(12)->sequence(fn ($sequence) => ['client_code' => sprintf('C%02d', $sequence->index + 1)])->create();

        foreach ($clients as $index => $client) {
            foreach (range(1, $index === 0 ? 6 : 1) as $session) {
                IndividualCounsellingLog::create([
                    'client_id' => $client->id, 'session_date' => now()->setDate(2026, 9, 20 + $index)->addWeeks($session - 1)->toDateString(),
                ]);
            }
        }

        Excel::store(new LogBookExport, 'log.xlsx', 'local');

        $tracker = IOFactory::load(Storage::disk('local')->path('log.xlsx'))->getSheetByName('CLIENT TRACKER');

        $this->assertSame('C01', $tracker->getCell('B5')->getValue());
        $this->assertSame('C12', $tracker->getCell('B16')->getValue());
        $this->assertSame(12, $tracker->getCell('A16')->getValue());
        $this->assertSame("Session 6\nDate", $tracker->getCell('J4')->getValue());
        $this->assertNotNull($tracker->getCell('J5')->getValue());
        $this->assertSame('=COUNTA(E5:J5)', $tracker->getCell('K5')->getValue());
        $this->assertEquals(6, $tracker->getCell('K5')->getCalculatedValue());
        $this->assertEquals(1, $tracker->getCell('K16')->getCalculatedValue());
        $this->assertStringStartsWith('* Minimum 3 sessions', $tracker->getCell('A18')->getValue());
    }

    public function test_progress_summary_totals_hours_by_component_against_their_targets(): void
    {
        $client = Client::factory()->create();
        IndividualCounsellingLog::create(['client_id' => $client->id, 'session_date' => '2026-09-15', 'duration_hours' => 66]);
        LogBookEntry::factory()->create(['activity' => LogBookActivity::GuidanceActivities, 'duration_hours' => 5, 'session_date' => '2026-09-16']);

        $summary = LogBookEntry::progressSummary()->keyBy('label');

        $individual = $summary->get('Individual Counselling');
        $this->assertSame(66, $individual['target']);
        $this->assertEquals(66, $individual['completed']);
        $this->assertEquals(0, $individual['remaining']);
        $this->assertSame(100.0, $individual['percent']);
        $this->assertSame('Complete', $individual['status']);

        $guidance = $summary->get('Guidance & Administration');
        $this->assertEquals(6, $guidance['completed']); // 5 guidance + 1h admin mirrored from the individual log
        $this->assertSame('Below Target', $guidance['status']);

        $career = $summary->get('Career / Family / Couple Counselling');
        $this->assertSame(0, $career['target']);
        $this->assertNull($career['percent']);
        $this->assertSame('—', $career['status']);

        $directContact = $summary->get('TOTAL Direct Client Contact');
        $this->assertSame(96, $directContact['target']);
        $this->assertEquals(66, $directContact['completed']);

        $grandTotal = $summary->get('GRAND TOTAL');
        $this->assertEquals(72, $grandTotal['completed']);
    }

    public function test_the_progress_widget_appears_on_the_log_book_page(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageLogBookEntries::class)
            ->assertSeeLivewire(PracticumProgressOverview::class);
    }
}
