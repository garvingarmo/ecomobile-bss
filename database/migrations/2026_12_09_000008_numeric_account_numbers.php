<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Account numbers are digits only (owner, Dec 9 2026): EM1000001 becomes 1000001, the same digits. The old form is
 * still understood wherever an account number is typed or sent (App\Models\Customer::accountQuery).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('customers')->where('account_number', 'like', 'EM%')->update(['account_number' => DB::raw('SUBSTR(account_number, 3)')]);
    }

    public function down(): void
    {
        DB::table('customers')->whereNotNull('account_number')->where('account_number', 'not like', 'EM%')
            ->update(['account_number' => DB::raw(DB::getDriverName() === 'sqlite' ? "'EM' || account_number" : "CONCAT('EM', account_number)")]);
    }
};
