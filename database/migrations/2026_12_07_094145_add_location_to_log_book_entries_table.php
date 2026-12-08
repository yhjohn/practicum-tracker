<?php

use App\Enums\LogBookActivity;
use App\Models\GroupCounsellingLog;
use App\Models\IndividualCounsellingLog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add a location to log book entries and fill counselling sessions from
     * their log's place.
     */
    public function up(): void
    {
        Schema::table('log_book_entries', function (Blueprint $table) {
            $table->string('location')->nullable()->after('start_time');
        });

        foreach ([IndividualCounsellingLog::class, GroupCounsellingLog::class] as $logClass) {
            $logClass::query()->whereNotNull('place')->each(
                fn (IndividualCounsellingLog|GroupCounsellingLog $log) => $log->logBookEntries()
                    ->where('activity', '!=', LogBookActivity::ManagementAndAdministration)
                    ->update(['location' => $log->place]),
            );
        }
    }

    public function down(): void
    {
        Schema::table('log_book_entries', function (Blueprint $table) {
            $table->dropColumn('location');
        });
    }
};
