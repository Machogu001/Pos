<?php

namespace Tests\Unit;

use App\Services\BusinessCentralSaleSubmission;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BusinessCentralSaleSubmissionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('bc_posting_guard_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('installation_id', 32);
        });
        DB::table('bc_posting_guard_settings')->insert(['id' => 1, 'installation_id' => str_repeat('a', 32)]);
        Schema::create('transactions', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('business_id');
            $table->unsignedInteger('created_by');
            $table->string('bc_posting_key')->nullable()->unique();
        });
        Schema::create('bc_sale_submission_guards', function (Blueprint $table) {
            $table->string('posting_key')->primary();
            $table->unsignedInteger('business_id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('transaction_id')->nullable();
            $table->string('status');
            $table->text('last_error')->nullable();
            $table->longText('recovery_snapshot')->nullable();
            $table->timestamps();
        });
    }

    public function test_uncertain_submission_is_held_and_cannot_be_claimed_again(): void
    {
        $key = BusinessCentralSaleSubmission::webKey(str_repeat('a', 32), 1, 2);
        $submission = BusinessCentralSaleSubmission::acquire($key, 1, 2);
        $submission->markRemoteStarted();
        $submission->finish();

        $this->assertDatabaseHas('bc_sale_submission_guards', ['posting_key' => $key, 'status' => 'held']);
        $this->assertNull(BusinessCentralSaleSubmission::acquire($key, 1, 2));
        $outcome = BusinessCentralSaleSubmission::duplicateOutcome($key, 1, 2);
        $this->assertFalse($outcome['completed']);
        $this->assertStringContainsString('reconciliation', $outcome['message']);
        $formatted = BusinessCentralSaleSubmission::displayReference($key);
        $this->assertMatchesRegularExpression('/\AP(?:-[0-9A-F]{4}){10}\z/', $formatted);
        $this->assertSame($key, str_replace('-', '', $formatted));
        $this->assertStringContainsString($formatted, $outcome['message']);
    }

    public function test_web_references_are_scoped_by_cashier_and_token(): void
    {
        $token = str_repeat('a', 32);
        $first = BusinessCentralSaleSubmission::webKey($token, 1, 2);
        $otherSale = BusinessCentralSaleSubmission::webKey(str_repeat('b', 32), 1, 2);
        $otherCashier = BusinessCentralSaleSubmission::webKey($token, 1, 3);

        $this->assertNotSame($first, $otherSale);
        $this->assertNotSame($first, $otherCashier);
        $submission = BusinessCentralSaleSubmission::acquire($first, 1, 2);
        $submission->markRemoteStarted();
        $submission->finish();
        $this->assertNull(BusinessCentralSaleSubmission::acquire($first, 1, 2));
        $different = BusinessCentralSaleSubmission::acquire($otherSale, 1, 2);
        $this->assertNotNull($different);
        $different->finish();
        $different = BusinessCentralSaleSubmission::acquire($otherCashier, 1, 3);
        $this->assertNotNull($different);
        $different->finish();
    }

    public function test_locally_rejected_submission_can_be_retried_without_remote_posting(): void
    {
        $key = BusinessCentralSaleSubmission::webKey(str_repeat('b', 32), 1, 2);
        BusinessCentralSaleSubmission::acquire($key, 1, 2)->finish();

        $this->assertDatabaseMissing('bc_sale_submission_guards', ['posting_key' => $key]);
        $retry = BusinessCentralSaleSubmission::acquire($key, 1, 2);
        $this->assertNotNull($retry);
        $retry->finish();
    }

    public function test_shared_suspended_sale_remains_blocked_for_another_cashier(): void
    {
        $key = BusinessCentralSaleSubmission::existingSaleKey(1, 10);
        $submission = BusinessCentralSaleSubmission::acquire($key, 1, 2, true);
        $submission->markRemoteStarted();
        $submission->finish();

        $this->assertNull(BusinessCentralSaleSubmission::acquire($key, 1, 3, true));
        $outcome = BusinessCentralSaleSubmission::duplicateOutcome($key, 1, 3, true);
        $this->assertFalse($outcome['completed']);
        $this->assertStringContainsString('reconciliation', $outcome['message']);
    }

    public function test_held_sale_retains_only_encrypted_recovery_details(): void
    {
        $key = BusinessCentralSaleSubmission::webKey(str_repeat('c', 32), 1, 2);
        $submission = BusinessCentralSaleSubmission::acquire($key, 1, 2);
        $submission->saveRecoverySnapshot([
            'contact_id' => 3,
            'products' => [['variation_id' => 7, 'quantity' => 2]],
            'payment' => [['method' => 'card', 'amount' => 20, 'card_number' => '4111111111111111', 'card_security' => '123']],
        ], 'web');
        $submission->markRemoteStarted();
        $submission->finish();

        $stored = DB::table('bc_sale_submission_guards')->where('posting_key', $key)->value('recovery_snapshot');
        $this->assertStringNotContainsString('4111111111111111', $stored);
        $snapshot = json_decode(Crypt::decryptString($stored), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(7, $snapshot['products'][0]['variation_id']);
        $this->assertSame(['method' => 'card', 'amount' => 20], $snapshot['payment'][0]);
    }

    public function test_committed_sale_is_recorded_and_duplicate_is_not_recreated(): void
    {
        $key = BusinessCentralSaleSubmission::mobileKey('offline-reference', 1, 2);
        $submission = BusinessCentralSaleSubmission::acquire($key, 1, 2);
        $submission->saveRecoverySnapshot(['contact_id' => 3], 'mobile');
        $submission->markRemoteStarted();
        $id = DB::table('transactions')->insertGetId([
            'business_id' => 1,
            'created_by' => 2,
            'bc_posting_key' => $key,
        ]);
        $submission->finish();

        $this->assertDatabaseHas('bc_sale_submission_guards', [
            'posting_key' => $key, 'status' => 'completed', 'transaction_id' => $id,
            'recovery_snapshot' => null,
        ]);
        $this->assertNull(BusinessCentralSaleSubmission::acquire($key, 1, 2));
        $outcome = BusinessCentralSaleSubmission::duplicateOutcome($key, 1, 2);
        $this->assertTrue($outcome['completed']);
        $this->assertStringContainsString('already saved', $outcome['message']);
    }
}
