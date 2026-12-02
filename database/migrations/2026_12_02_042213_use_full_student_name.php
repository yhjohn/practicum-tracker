<?php

use App\Models\GroupCounsellingLog;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    private const SHORT_NAME = 'Joleen Poh';

    private const FULL_NAME = 'Joleen Poh Ee Bing';

    /**
     * DOCX exports print the user's name (individual) and each group log's
     * facilitator_name (defaulted from the user's name), so both need the full name.
     */
    public function up(): void
    {
        $this->rename(self::SHORT_NAME, self::FULL_NAME);
    }

    public function down(): void
    {
        $this->rename(self::FULL_NAME, self::SHORT_NAME);
    }

    private function rename(string $from, string $to): void
    {
        User::where('name', $from)->update(['name' => $to]);
        GroupCounsellingLog::where('facilitator_name', $from)->update(['facilitator_name' => $to]);
    }
};
