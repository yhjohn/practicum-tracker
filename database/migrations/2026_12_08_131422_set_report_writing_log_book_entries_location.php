<?php

use App\Enums\LogBookActivity;
use App\Models\LogBookEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Case reports are written at home, so the administration entries mirrored
     * from counselling logs get that location.
     */
    public function up(): void
    {
        $this->reportWritingEntries()->update(['location' => LogBookEntry::REPORT_WRITING_LOCATION]);
    }

    public function down(): void
    {
        $this->reportWritingEntries()->update(['location' => null]);
    }

    private function reportWritingEntries(): Builder
    {
        return DB::table('log_book_entries')
            ->whereNotNull('loggable_id')
            ->where('activity', LogBookActivity::ManagementAndAdministration->value);
    }
};
