<?php

use App\Models\IndividualCounsellingLog;
use App\Models\LogBookEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Individual counselling logs whose session or report-writing hour clashed
     * with another log book entry. Group logs and seminars stay fixed. Each row
     * only changes while it still holds its "from" values, so later manual
     * edits are never overwritten.
     *
     * @var array<int, array{from: array<string, string>, to: array<string, string>}>
     */
    private const INDIVIDUAL_LOGS = [
        // J08 session clashed with D06 at 10:00 on 13 Oct.
        24 => ['from' => ['start_time' => '10:00:00'], 'to' => ['start_time' => '14:00:00']],
        // F11 report hour clashed with Managing Anxiety group session, 14 Oct.
        23 => ['from' => ['written_at' => '2026-10-14 10:58:00'], 'to' => ['written_at' => '2026-10-14 09:45:00']],
        // A14 and E13 sessions fell inside the 17 Oct seminar.
        18 => ['from' => ['start_time' => '09:00:00'], 'to' => ['start_time' => '14:00:00']],
        19 => ['from' => ['start_time' => '12:00:00'], 'to' => ['start_time' => '15:00:00']],
        // C15 report hour clashed with manual admin #157 and A14 report hour, 17 Oct.
        45 => ['from' => ['written_at' => '2026-10-17 23:05:05'], 'to' => ['written_at' => '2026-10-17 19:30:00']],
        // P03 session clashed with Discovering Myself group session, 18 Oct.
        28 => ['from' => ['start_time' => '10:00:00'], 'to' => ['start_time' => '09:00:00']],
        // L04 session clashed with Managing Anxiety report hour, 21 Oct.
        26 => ['from' => ['start_time' => '14:30:00'], 'to' => ['start_time' => '13:00:00']],
        // Y09 report hour clashed with A12 session, 30 Oct.
        33 => ['from' => ['written_at' => '2026-10-30 15:39:31'], 'to' => ['written_at' => '2026-10-30 16:30:00']],
        // A14 and E13 sessions and A12 report hour fell inside the 31 Oct seminar.
        40 => ['from' => ['start_time' => '10:00:00'], 'to' => ['start_time' => '14:00:00']],
        17 => ['from' => ['start_time' => '12:00:00'], 'to' => ['start_time' => '19:00:00']],
        38 => ['from' => ['written_at' => '2026-10-31 13:23:51'], 'to' => ['written_at' => '2026-10-31 17:30:00']],
        // C15 report hour clashed with Discovering Myself report hour, 8 Nov.
        48 => ['from' => ['written_at' => '2026-11-08 14:17:13'], 'to' => ['written_at' => '2026-11-08 13:00:00']],
        // A19 report hour clashed with Exam Stress group session, 19 Nov.
        56 => ['from' => ['written_at' => '2026-11-19 14:29:50'], 'to' => ['written_at' => '2026-11-19 13:00:00']],
        // E13 session fell inside the 21 Nov seminar; its report hour clashed with the 22 Nov group session.
        57 => [
            'from' => ['start_time' => '12:00:00', 'written_at' => '2026-11-22 10:10:53'],
            'to' => ['start_time' => '14:00:00', 'written_at' => '2026-11-21 19:00:00'],
        ],
        // E10 session clashed with Discovering Myself report hour, 22 Nov.
        58 => ['from' => ['start_time' => '15:00:00'], 'to' => ['start_time' => '15:30:00']],
    ];

    /**
     * Manual log book entries (no counselling log behind them) that clashed
     * with a report-writing hour.
     *
     * @var array<int, array{from: array<string, string>, to: array<string, string>}>
     */
    private const MANUAL_ENTRIES = [
        146 => ['from' => ['start_time' => '21:00:00'], 'to' => ['start_time' => '19:30:00']],
        142 => ['from' => ['start_time' => '21:00:00'], 'to' => ['start_time' => '21:15:00']],
    ];

    public function up(): void
    {
        $this->apply('from', 'to');
    }

    public function down(): void
    {
        $this->apply('to', 'from');
    }

    private function apply(string $current, string $target): void
    {
        // written_at holds wall-clock time as UTC; stop the server's zone shifting it.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("SET time_zone = '+00:00'");
        }

        foreach (self::INDIVIDUAL_LOGS as $id => $change) {
            // Query-builder update skips model events, so written_at is not re-randomised
            // and no progress journey is re-drafted.
            $updated = IndividualCounsellingLog::whereKey($id)->where($change[$current])->update($change[$target]);

            if ($updated === 1) {
                LogBookEntry::syncFrom(IndividualCounsellingLog::find($id));
            }
        }

        foreach (self::MANUAL_ENTRIES as $id => $change) {
            LogBookEntry::whereKey($id)->whereNull('loggable_type')->where($change[$current])->update($change[$target]);
        }
    }
};
