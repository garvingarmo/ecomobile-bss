<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer profile (owner, Dec 9 2026): date of birth, notification settings, the Telgoo5 account number (until
 * Telgoo5 is retired), the line's own enrollment ID, device and eSIM, the NetworkIP account ID, notes, and the caller
 * verification log (personal details stay hidden until the caller is verified, as in Maven).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->date('dob')->nullable()->after('last_name');
            $table->string('t5_account_number', 30)->nullable()->after('t5_customer_id');
            $table->boolean('notify_txn_email')->default(true);
            $table->boolean('notify_txn_sms')->default(true);
            $table->boolean('notify_mkt_email')->default(false);
            $table->boolean('notify_mkt_sms')->default(false);
        });
        Schema::table('lines', function (Blueprint $table) {
            $table->string('enrollment_id', 12)->nullable()->unique()->after('id');   // EN + 7 digits, the BSS's own
            $table->string('make_model', 80)->nullable()->after('imei');
            $table->boolean('is_esim')->default(false)->after('make_model');
        });
        // the lines already in the BSS get theirs (new lines get it when saved: App\Models\Line)
        foreach (DB::table('lines')->whereNull('enrollment_id')->pluck('id') as $id) {
            DB::table('lines')->where('id', $id)->update(['enrollment_id' => 'EN'.(1_000_000 + $id)]);
        }
        Schema::table('ild_accounts', function (Blueprint $table) {
            $table->string('netip_account_id', 20)->nullable()->after('pin');
        });
        Schema::create('customer_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('line_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 16)->default('general');   // general, call, billing, port, complaint
            $table->text('body');
            $table->boolean('pinned')->default(false);
            $table->string('by', 150);
            $table->timestamp('voided_at')->nullable();
            $table->string('voided_by', 150)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['customer_id', 'id']);
        });
        Schema::create('caller_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->string('method', 12);                     // pin, photo_id, skipped
            $table->string('detail', 255)->nullable();        // the reason when skipped, the ID type when photo ID
            $table->string('ip', 45)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['customer_id', 'user_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('caller_verifications');
        Schema::dropIfExists('customer_notes');
        Schema::table('ild_accounts', fn (Blueprint $table) => $table->dropColumn('netip_account_id'));
        Schema::table('lines', function (Blueprint $table) {
            $table->dropUnique(['enrollment_id']);
            $table->dropColumn(['enrollment_id', 'make_model', 'is_esim']);
        });
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn(['dob', 't5_account_number', 'notify_txn_email', 'notify_txn_sms', 'notify_mkt_email', 'notify_mkt_sms']));
    }
};
