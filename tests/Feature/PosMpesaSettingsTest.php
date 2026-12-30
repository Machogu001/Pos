<?php

namespace Tests\Feature;

use App\Business;
use App\BusinessPosMpesaSetting;
use App\Http\Controllers\MpesaController;
use App\MpesaPayment;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PosMpesaSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $user = User::factory()->create();
        $currency = DB::table('currencies')->insertGetId([
            'country' => 'Kenya', 'currency' => 'Shilling', 'code' => 'KES', 'symbol' => 'KSh',
            'thousand_separator' => ',', 'decimal_separator' => '.',
        ]);
        $business = Business::create([
            'name' => 'Test', 'currency_id' => $currency, 'owner_id' => $user->id,
            'tax_number_1' => 'P000000000A', 'tax_label_1' => 'PIN',
            'stop_selling_before' => 0, 'weighing_scale_setting' => '{}',
        ]);
        $user->update(['business_id' => $business->id]);
        $layout = \App\InvoiceLayout::create(['name' => 'Default', 'business_id' => $business->id]);
        $scheme = \App\InvoiceScheme::create([
            'business_id' => $business->id, 'name' => 'Default', 'scheme_type' => 'blank',
            'start_number' => 1, 'invoice_count' => 0, 'total_digits' => 4, 'is_default' => true,
        ]);
        $location = [
            'business_id' => $business->id, 'country' => 'Kenya', 'state' => 'Nairobi',
            'city' => 'Nairobi', 'zip_code' => '00100', 'invoice_scheme_id' => $scheme->id,
            'invoice_layout_id' => $layout->id, 'is_active' => true,
        ];
        $first = DB::table('business_locations')->insertGetId($location + ['name' => 'First']);
        $second = DB::table('business_locations')->insertGetId($location + ['name' => 'Second']);
        return [$business, $user, $first, $second];
    }

    public function test_mpesa_transaction_history_respects_permission_business_and_branch_access(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        [$otherBusiness, , $foreign] = $this->fixture();
        Route::middleware('web')->get('/test-mpesa-transactions', [\App\Http\Controllers\MpesaTransactionsController::class, 'index']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id]);
        $this->get('/test-mpesa-transactions')->assertForbidden();

        $user->givePermissionTo(Permission::findOrCreate('mpesa_transactions.view'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        foreach ([
            ['business' => $business->id, 'location' => $first, 'code' => 'VISIBLE001', 'type' => 'sell', 'status' => 'paid'],
            ['business' => $business->id, 'location' => $second, 'code' => 'OTHERBRANCH1', 'type' => 'sell', 'status' => 'paid'],
            ['business' => $business->id, 'location' => null, 'code' => 'SUBSCRIPTION1', 'type' => 'subscription', 'status' => 'paid'],
            ['business' => $business->id, 'location' => $first, 'code' => 'PURCHASE001', 'type' => 'purchase', 'status' => 'failed'],
            ['business' => $otherBusiness->id, 'location' => $foreign, 'code' => 'FOREIGN001', 'type' => 'sell', 'status' => 'paid'],
        ] as $item) {
            MpesaPayment::create([
                'business_id' => $item['business'], 'pos_location_id' => $item['location'],
                'phone_number' => '254712345678', 'amount' => 50, 'payer_name' => '<script>alert(1)</script>',
                'payment_type' => $item['type'], 'transaction_status' => $item['status'],
                'mpesa_receipt_number' => $item['code'], 'account_reference' => $item['code'],
            ]);
        }
        MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $first, 'phone_number' => '254712345678',
            'amount' => 80, 'payment_type' => 'sell', 'transaction_status' => 'paid',
            'mpesa_receipt_number' => 'DIRECTHIST1', 'c2b_receipt_id' => 'DIRECTHIST1',
            'account_reference' => 'DIRECTHIST1',
        ]);
        $parent = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'HO', 'shortcode' => '7056023',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        \App\PosC2bParentConfirmation::create([
            'parent_id' => $parent->id, 'receipt' => 'HELDHISTORY1', 'recipient' => '7056023',
            'amount' => 50, 'paid_at' => now(), 'status' => 'held',
        ]);

        $response = $this->get('/test-mpesa-transactions')->assertOk()
            ->assertSee('VISIBLE001')->assertSee('PURCHASE001')->assertSee('DIRECTHIST1')
            ->assertSee('class="mpesa-summary-value">130.00</strong>', false)
            ->assertDontSee('OTHERBRANCH1')->assertDontSee('SUBSCRIPTION1')
            ->assertDontSee('HELDHISTORY1')->assertDontSee('FOREIGN001')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $this->get('/test-mpesa-transactions?location_id='.$second)->assertForbidden();
        $this->get('/test-mpesa-transactions?search=VISIBLE&status=paid')
            ->assertOk()->assertSee('VISIBLE001')->assertDontSee('PURCHASE001');
        $this->get('/test-mpesa-transactions?status=failed')
            ->assertOk()->assertSee('PURCHASE001')->assertDontSee('VISIBLE001');
        $this->get('/test-mpesa-transactions?status=not_failed')
            ->assertOk()->assertSee('VISIBLE001')->assertDontSee('PURCHASE001');
        $this->get('/test-mpesa-transactions?search=80')
            ->assertOk()->assertSee('DIRECTHIST1')->assertDontSee('VISIBLE001');
        $this->get('/test-mpesa-transactions?to='.now()->format('Y-m-d'))->assertOk();
        $this->get('/test-mpesa-transactions?from=2026-12-27&to=2026-12-26')->assertSessionHasErrors('to');

        $user->givePermissionTo(Permission::findOrCreate('access_all_locations'));
        $this->get('/test-mpesa-transactions')->assertOk()->assertSee('OTHERBRANCH1')
            ->assertDontSee('SUBSCRIPTION1')->assertDontSee('HELDHISTORY1');
        $user->revokePermissionTo('mpesa_transactions.view');
        $user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('Admin#'.$business->id, 'web'));
        $this->get('/test-mpesa-transactions')->assertOk()
            ->assertSee('VISIBLE001')->assertSee('OTHERBRANCH1')->assertSee('SUBSCRIPTION1')
            ->assertSee('HELDHISTORY1')->assertSee('class="mpesa-summary-value">280.00</strong>', false)->assertDontSee('FOREIGN001');
        $this->get('/test-mpesa-transactions?status=held')
            ->assertOk()->assertSee('HELDHISTORY1')->assertDontSee('VISIBLE001');
        $this->get('/test-mpesa-transactions?search=80')
            ->assertOk()->assertSee('DIRECTHIST1')->assertDontSee('VISIBLE001');
        $this->get('/test-mpesa-transactions?location_id='.$second)
            ->assertOk()->assertSee('OTHERBRANCH1')->assertDontSee('VISIBLE001')->assertDontSee('SUBSCRIPTION1');
        $this->withSession(['user.business_id' => $otherBusiness->id])
            ->get('/test-mpesa-transactions')->assertForbidden();
    }

    public function test_mpesa_transaction_history_paginates_without_dropping_records(): void
    {
        [$business, $user, $first] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('mpesa_transactions.view'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        Route::middleware('web')->get('/test-mpesa-history-pages', [\App\Http\Controllers\MpesaTransactionsController::class, 'index']);
        for ($i = 1; $i <= 51; $i++) {
            MpesaPayment::create([
                'business_id' => $business->id, 'pos_location_id' => $first, 'phone_number' => '254712345678',
                'amount' => 50, 'payment_type' => 'sell', 'transaction_status' => 'paid',
                'mpesa_receipt_number' => sprintf('PAGE%05d', $i), 'account_reference' => 'PAGE-'.$i,
            ]);
        }
        $this->actingAs($user)->withSession(['user.business_id' => $business->id]);
        $this->get('/test-mpesa-history-pages')->assertOk()->assertSee('PAGE00051')->assertDontSee('PAGE00001')
            ->assertSee('class="mpesa-summary-value">2,550.00</strong>', false);
        $this->get('/test-mpesa-history-pages?page=2')->assertOk()->assertSee('PAGE00001')->assertDontSee('PAGE00051')
            ->assertSee('class="mpesa-summary-value">2,550.00</strong>', false);
    }

    public function test_mpesa_exports_follow_filters_and_permissions_across_all_pages(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        [$otherBusiness, , $foreign] = $this->fixture();
        Route::middleware('web')->get('/test-mpesa-export', [\App\Http\Controllers\MpesaTransactionsController::class, 'index']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id]);
        $this->get('/test-mpesa-export?export=xlsx')->assertForbidden();
        $this->get('/test-mpesa-export?export=pdf')->assertForbidden();
        $user->givePermissionTo(Permission::findOrCreate('mpesa_transactions.view'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));

        for ($i = 1; $i <= 51; $i++) {
            $payment = MpesaPayment::create([
                'business_id' => $business->id, 'pos_location_id' => $first,
                'phone_number' => '0712345678', 'payer_name' => '=1+1', 'amount' => 50,
                'payment_type' => 'sell', 'transaction_status' => 'paid',
                'mpesa_receipt_number' => sprintf('EXPORT%05d', $i),
                'account_reference' => 'EXPORT-'.$i,
            ]);
            DB::table('mpesa_payments')->where('id', $payment->id)->update(['phone_number' => '0712345678']);
            if ($i === 1) {
                DB::table('mpesa_payments')->where('id', $payment->id)->update(['created_at' => now()->subDay()]);
            }
        }
        foreach ([
            [$business->id, $second, 'OTHERBRANCH'],
            [$business->id, null, 'NO-BRANCH'],
            [$otherBusiness->id, $foreign, 'OTHERBUSINESS'],
        ] as [$businessId, $location, $receipt]) {
            MpesaPayment::create([
                'business_id' => $businessId, 'pos_location_id' => $location,
                'phone_number' => '0712345678', 'amount' => 100, 'payment_type' => 'sell',
                'transaction_status' => 'paid', 'mpesa_receipt_number' => $receipt,
                'account_reference' => $receipt,
            ]);
        }
        MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $first,
            'phone_number' => '0712345678', 'amount' => 100, 'payment_type' => 'sell',
            'transaction_status' => 'failed', 'mpesa_receipt_number' => 'FAILED-EXPORT',
            'account_reference' => 'FAILED-EXPORT',
        ]);
        $from = now()->subDay()->format('d/m/Y');
        $to = now()->format('d/m/Y');
        $query = http_build_query(['status' => 'paid', 'location_id' => $first, 'from' => $from, 'to' => $to, 'search' => '=1+1', 'page' => 2]);
        $response = $this->get('/test-mpesa-export?'.$query.'&export=xlsx')->assertOk();
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();
        $this->assertSame(59, $sheet->getHighestRow());
        $this->assertContains('A1:I1', $sheet->getMergeCells());
        $this->assertContains('B3:I3', $sheet->getMergeCells());
        $this->assertTrue($sheet->getStyle('A8')->getFont()->getBold());
        $this->assertSame('A9', $sheet->getFreezePane());
        $this->assertSame($from, $sheet->getCell('B3')->getValue());
        $this->assertSame($to, $sheet->getCell('B4')->getValue());
        $this->assertSame('First', $sheet->getCell('B5')->getValue());
        $this->assertSame('Paid', $sheet->getCell('B6')->getValue());
        $this->assertSame('=1+1', $sheet->getCell('B7')->getValue());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $sheet->getCell('B7')->getDataType());
        $this->assertSame('EXPORT00051', $sheet->getCell('G9')->getValue());
        $this->assertSame('EXPORT00001', $sheet->getCell('G59')->getValue());
        $this->assertSame('=1+1', $sheet->getCell('D9')->getValue());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $sheet->getCell('D9')->getDataType());
        $this->assertSame('0712345678', $sheet->getCell('E9')->getValue());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $sheet->getCell('E9')->getDataType());
        $this->assertEquals(50, $sheet->getCell('F9')->getValue());
        unlink($response->baseResponse->getFile()->getPathname());

        $pdf = $this->get('/test-mpesa-export?'.$query.'&export=pdf')->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertSame('no-store, private', $pdf->headers->get('Cache-Control'));
        $this->get('/test-mpesa-export?export=pdf&location_id='.$second)->assertForbidden();
        $this->get('/test-mpesa-export?export=invalid')->assertSessionHasErrors('export');

        $page = $this->get('/test-mpesa-export?from=&to=&page=2')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/href="([^"]*export=xlsx[^"]*)"/', $page);
        preg_match('/href="([^"]*export=xlsx[^"]*)"/', $page, $matches);
        parse_str(parse_url(html_entity_decode($matches[1]), PHP_URL_QUERY), $exportParams);
        $this->assertSame('', $exportParams['from']);
        $this->assertSame('', $exportParams['to']);
        $this->assertArrayNotHasKey('page', $exportParams);
    }

    public function test_mpesa_pdf_export_uses_the_same_filtered_admin_rows(): void
    {
        [$business, $user, $first] = $this->fixture();
        $user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('Admin#'.$business->id, 'web'));
        Route::middleware('web')->get('/test-mpesa-export-admin', [\App\Http\Controllers\MpesaTransactionsController::class, 'index']);
        $parent = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'HO', 'shortcode' => '7056023',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        \App\PosC2bParentConfirmation::create([
            'parent_id' => $parent->id, 'receipt' => 'HELD-EXPORT', 'recipient' => '7056023',
            'amount' => 50, 'paid_at' => now(), 'status' => 'held', 'payer_name' => '<script>test</script>',
        ]);
        MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $first, 'phone_number' => '0712345678',
            'amount' => 100, 'payment_type' => 'sell', 'transaction_status' => 'paid',
            'mpesa_receipt_number' => 'PAID-EXPORT',
            'account_reference' => 'PAID-EXPORT',
        ]);
        $pdf = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('setPaper')->once()->with('a4', 'landscape')->andReturnSelf();
        $pdf->shouldReceive('download')->once()->with('mpesa-transactions.pdf')->andReturn(response('%PDF-test'));
        \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('loadView')->once()
            ->withArgs(function ($view, $data) {
                $this->assertSame('mpesa.transactions-pdf', $view);
                $this->assertCount(1, $data['rows']);
                $this->assertSame('HELD-EXPORT', $data['rows'][0][6]);
                $this->assertEquals(50, $data['confirmedTotal']);
                $this->assertSame('Held', $data['filters'][__('messages.status')]);
                $this->assertSame('All', $data['filters'][__('messages.location')]);
                $this->assertSame(now()->format('d/m/Y'), $data['filters'][__('payment.mpesa_transactions_from')]);
                $html = view($view, $data)->render();
                $this->assertStringContainsString('Applied filters', $html);
                $this->assertStringContainsString('&lt;script&gt;test&lt;/script&gt;', $html);
                $this->assertStringNotContainsString('<script>test</script>', $html);
                $this->assertStringNotContainsString('PAID-EXPORT', $html);

                return true;
            })->andReturn($pdf);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id])
            ->get('/test-mpesa-export-admin?export=pdf&status=held')->assertOk();
    }

    public function test_mpesa_history_defaults_to_today_and_totals_only_confirmed_payments_in_the_selected_period(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('mpesa_transactions.view'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        Route::middleware('web')->get('/test-mpesa-history-dates', [\App\Http\Controllers\MpesaTransactionsController::class, 'index']);
        foreach ([
            ['TODAY-PAID', 'paid', 20, $first, now()],
            ['YESTERDAY-PAID', 'success', 40, $first, now()->subDay()],
            ['TODAY-PENDING', 'pending', 25, $first, now()],
            ['TODAY-FAILED', 'failed', 30, $first, now()],
            ['OTHER-BRANCH', 'paid', 100, $second, now()],
        ] as [$reference, $status, $amount, $location, $created]) {
            $payment = MpesaPayment::create([
                'business_id' => $business->id, 'pos_location_id' => $location, 'phone_number' => '254712345678',
                'amount' => $amount, 'payment_type' => 'sell', 'transaction_status' => $status,
                'account_reference' => $reference, 'payer_name' => $reference,
            ]);
            $payment->created_at = $created;
            $payment->save();
        }
        $today = now()->format('d/m/Y');
        $yesterday = now()->subDay()->format('d/m/Y');
        $this->actingAs($user)->withSession(['user.business_id' => $business->id]);
        $this->get('/test-mpesa-history-dates')->assertOk()
            ->assertSee('value="'.$today.'"', false)->assertSee('TODAY-PAID')->assertDontSee('YESTERDAY-PAID')
            ->assertSee('class="mpesa-summary-value">20.00</strong>', false);
        $this->get('/test-mpesa-history-dates?'.http_build_query(['from' => $yesterday, 'to' => $today]))
            ->assertOk()->assertSee('YESTERDAY-PAID')->assertSee('class="mpesa-summary-value">60.00</strong>', false);
        $this->get('/test-mpesa-history-dates?'.http_build_query(['from' => $yesterday, 'to' => $yesterday]))
            ->assertOk()->assertSee('class="mpesa-summary-value">40.00</strong>', false)->assertDontSee('TODAY-PAID');
        $this->get('/test-mpesa-history-dates?from=&to=&status=failed')
            ->assertOk()->assertSee('TODAY-FAILED')->assertSee('class="mpesa-summary-value">0.00</strong>', false);
        $this->get('/test-mpesa-history-dates?'.http_build_query(['from' => $today, 'to' => $yesterday]))
            ->assertSessionHasErrors('to');
        $this->get('/test-mpesa-history-dates?from[]=invalid')->assertSessionHasErrors('from');
    }

    public function test_failed_mpesa_deletion_requires_permission_and_rechecks_scope_and_status(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        [$otherBusiness, , $foreign] = $this->fixture();
        $make = function ($businessId, $location, $reference, $status = 'failed', $extra = []) {
            return MpesaPayment::create(array_merge([
                'business_id' => $businessId, 'pos_location_id' => $location, 'phone_number' => '254712345678',
                'amount' => 50, 'payment_type' => 'sell', 'transaction_status' => $status,
                'account_reference' => $reference, 'checkout_request_id' => 'CHECKOUT-'.$reference,
            ], $extra));
        };
        $firstFailed = $make($business->id, $first, 'DELETE-FIRST');
        $secondFailed = $make($business->id, $first, 'DELETE-SECOND');
        $otherBranch = $make($business->id, $second, 'DELETE-BRANCH');
        $branchless = $make($business->id, null, 'DELETE-BRANCHLESS');
        $foreignPayment = $make($otherBusiness->id, $foreign, 'DELETE-FOREIGN');
        $paid = $make($business->id, $first, 'DELETE-PAID', 'paid');
        $receipt = $make($business->id, $first, 'DELETE-RECEIPT', 'failed', ['mpesa_receipt_number' => 'RECORDED01']);
        $settled = $make($business->id, $first, 'DELETE-SETTLED', 'failed', ['paid_at' => now()]);
        $consumed = $make($business->id, $first, 'DELETE-CONSUMED', 'failed', ['consumed_at' => now()]);
        $user->givePermissionTo(Permission::findOrCreate('mpesa_transactions.view'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        Route::middleware('web')->delete('/test-mpesa-delete', [\App\Http\Controllers\MpesaTransactionsController::class, 'deleteFailed']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id]);
        $this->deleteJson('/test-mpesa-delete', ['ids' => [$firstFailed->id]])->assertForbidden();
        $user->givePermissionTo(Permission::findOrCreate('mpesa_transactions.delete_failed'));
        $user->revokePermissionTo('mpesa_transactions.view');
        $this->deleteJson('/test-mpesa-delete', ['ids' => [$firstFailed->id]])->assertForbidden();
        $user->givePermissionTo('mpesa_transactions.view');
        foreach ([$otherBranch, $branchless, $foreignPayment, $paid, $receipt, $settled, $consumed] as $protected) {
            $this->deleteJson('/test-mpesa-delete', ['ids' => [$firstFailed->id, $protected->id]])
                ->assertUnprocessable()->assertJsonValidationErrors('ids');
            $this->assertDatabaseHas('mpesa_payments', ['id' => $firstFailed->id]);
            $this->assertDatabaseHas('mpesa_payments', ['id' => $protected->id]);
        }
        $this->deleteJson('/test-mpesa-delete', ['ids' => [$firstFailed->id, $firstFailed->id]])
            ->assertUnprocessable();
        $this->deleteJson('/test-mpesa-delete', ['ids' => range(1, 51)])
            ->assertUnprocessable()->assertJsonValidationErrors('ids');
        $this->delete('/test-mpesa-delete', ['ids' => [$firstFailed->id, $secondFailed->id]])->assertRedirect();
        $this->assertDatabaseMissing('mpesa_payments', ['id' => $firstFailed->id]);
        $this->assertDatabaseMissing('mpesa_payments', ['id' => $secondFailed->id]);
        $this->assertDatabaseHas('mpesa_payments', ['id' => $paid->id]);

        $user->revokePermissionTo('mpesa_transactions.delete_failed');
        $user->revokePermissionTo('mpesa_transactions.view');
        $user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('Admin#'.$business->id, 'web'));
        $this->delete('/test-mpesa-delete', ['ids' => [$branchless->id]])->assertRedirect();
        $this->assertDatabaseMissing('mpesa_payments', ['id' => $branchless->id]);
        $this->assertDatabaseHas('mpesa_payments', ['id' => $foreignPayment->id]);
    }

    public function test_failed_mpesa_deletion_rejects_linked_records_and_changed_status(): void
    {
        [$business, $user, $first] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('mpesa_transactions.view'));
        $user->givePermissionTo(Permission::findOrCreate('mpesa_transactions.delete_failed'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        $payment = MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $first, 'phone_number' => '254712345678',
            'amount' => 50, 'payment_type' => 'sell', 'transaction_status' => 'failed',
            'account_reference' => 'LINKED-FAILED', 'checkout_request_id' => 'LINKED-CHECKOUT',
        ]);
        $parent = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'HO', 'shortcode' => '7056023',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        $confirmation = \App\PosC2bParentConfirmation::create([
            'parent_id' => $parent->id, 'receipt' => 'LINKEDFAIL1', 'recipient' => '7056023',
            'amount' => 50, 'paid_at' => now(), 'status' => 'duplicate', 'mpesa_payment_id' => $payment->id,
        ]);
        Route::middleware('web')->delete('/test-mpesa-delete-linked', [\App\Http\Controllers\MpesaTransactionsController::class, 'deleteFailed']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id]);
        $this->deleteJson('/test-mpesa-delete-linked', ['ids' => [$payment->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('ids');
        $confirmation->delete();
        $subscription = \App\Subscription::create([
            'user_id' => $user->id, 'plan_name' => 'Monthly', 'billing_cycle' => 'monthly',
            'amount' => 50, 'start_date' => now(), 'end_date' => now()->addMonth(),
            'status' => 'pending', 'pending_mpesa_payment_id' => $payment->id,
        ]);
        $this->deleteJson('/test-mpesa-delete-linked', ['ids' => [$payment->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('ids');
        $subscription->update(['pending_mpesa_payment_id' => null]);
        $sale = \App\Transaction::create([
            'business_id' => $business->id, 'location_id' => $first, 'type' => 'sell',
            'status' => 'final', 'payment_status' => 'paid', 'transaction_date' => now(),
            'total_before_tax' => 50, 'final_total' => 50, 'created_by' => $user->id,
        ]);
        $line = $sale->payment_lines()->create([
            'business_id' => $business->id, 'method' => 'cash', 'amount' => 50,
            'transaction_no' => 'LINKED-CHECKOUT', 'paid_on' => now(), 'created_by' => $user->id,
        ]);
        $this->deleteJson('/test-mpesa-delete-linked', ['ids' => [$payment->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('ids');
        $line->delete();
        $payment->update(['transaction_status' => 'paid']);
        $this->deleteJson('/test-mpesa-delete-linked', ['ids' => [$payment->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('ids');
        $this->assertDatabaseHas('mpesa_payments', ['id' => $payment->id, 'transaction_status' => 'paid']);
    }

    public function test_stale_callback_cannot_silently_save_a_deleted_payment(): void
    {
        [$business, , $first] = $this->fixture();
        $payment = MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $first, 'phone_number' => '254712345678',
            'amount' => 50, 'payment_type' => 'sell', 'transaction_status' => 'failed',
            'account_reference' => 'STALE-CALLBACK',
        ]);
        DB::table('mpesa_payments')->where('id', $payment->id)->delete();
        $payment->transaction_status = 'paid';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('M-Pesa payment no longer exists');
        app(\App\Services\MpesaReceiptGuard::class)->save($payment);
    }

    public function test_callback_for_deleted_payment_is_not_acknowledged_as_processed(): void
    {
        $request = \Illuminate\Http\Request::create('/mpesa/callback', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode([
            'Body' => ['stkCallback' => [
                'ResultCode' => 0, 'ResultDesc' => 'Success',
                'MerchantRequestID' => 'missing-merchant', 'CheckoutRequestID' => 'missing-checkout',
            ]],
        ]));
        $this->assertSame(404, app(MpesaController::class)->handleCallback($request)->getStatusCode());
    }

    public function test_select_all_failed_transactions_is_limited_to_the_current_page(): void
    {
        [$business, $user, $first] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('mpesa_transactions.view'));
        $user->givePermissionTo(Permission::findOrCreate('mpesa_transactions.delete_failed'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        Route::middleware('web')->get('/test-mpesa-failed-pages', [\App\Http\Controllers\MpesaTransactionsController::class, 'index']);
        for ($i = 1; $i <= 51; $i++) {
            MpesaPayment::create([
                'business_id' => $business->id, 'pos_location_id' => $first, 'phone_number' => '254712345678',
                'amount' => 50, 'payment_type' => 'sell', 'transaction_status' => 'failed',
                'account_reference' => 'FAILED-PAGE-'.$i,
            ]);
        }
        $this->actingAs($user)->withSession(['user.business_id' => $business->id]);
        $firstPage = $this->get('/test-mpesa-failed-pages')->assertOk()->getContent();
        $secondPage = $this->get('/test-mpesa-failed-pages?page=2')->assertOk()->getContent();
        $this->assertSame(50, substr_count($firstPage, 'class="mpesa-delete-item"'));
        $this->assertSame(1, substr_count($secondPage, 'class="mpesa-delete-item"'));
    }

    public function test_only_business_admin_can_configure_failed_mpesa_cleanup(): void
    {
        [$business, $user, $first] = $this->fixture();
        [$otherBusiness] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('mpesa_transactions.view'));
        $user->givePermissionTo(Permission::findOrCreate('mpesa_transactions.delete_failed'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        Route::middleware('web')->get('/test-mpesa-cleanup-page', [\App\Http\Controllers\MpesaTransactionsController::class, 'index']);
        Route::middleware('web')->post('/test-mpesa-cleanup-settings', [\App\Http\Controllers\MpesaTransactionsController::class, 'updateCleanupSettings']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id]);
        $this->get('/test-mpesa-cleanup-page')->assertOk()->assertDontSee('Automatic failed-transaction cleanup');
        $this->postJson('/test-mpesa-cleanup-settings', [
            'cleanup_enabled' => 1, 'retention_amount' => 1, 'retention_unit' => 'days',
        ])->assertForbidden();

        $user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('Admin#'.$business->id, 'web'));
        $this->get('/test-mpesa-cleanup-page')->assertOk()->assertSee('Automatic failed-transaction cleanup');
        $this->postJson('/test-mpesa-cleanup-settings', [
            'cleanup_enabled' => 1, 'retention_amount' => 0, 'retention_unit' => 'minutes',
        ])->assertUnprocessable()->assertJsonValidationErrors('retention_amount');
        $this->postJson('/test-mpesa-cleanup-settings', [
            'cleanup_enabled' => 1, 'retention_amount' => 2147483647, 'retention_unit' => 'days',
        ])->assertUnprocessable()->assertJsonValidationErrors('retention_amount');
        $this->post('/test-mpesa-cleanup-settings', [
            'cleanup_enabled' => 1, 'retention_amount' => 1, 'retention_unit' => 'minutes',
        ])->assertRedirect();
        $this->assertDatabaseHas('business', [
            'id' => $business->id, 'mpesa_failed_cleanup_enabled' => 1, 'mpesa_failed_cleanup_minutes' => 1,
        ]);
        $this->assertDatabaseHas('business', [
            'id' => $otherBusiness->id, 'mpesa_failed_cleanup_enabled' => 0, 'mpesa_failed_cleanup_minutes' => 1440,
        ]);
        $this->post('/test-mpesa-cleanup-settings', [
            'cleanup_enabled' => 0, 'retention_amount' => 1, 'retention_unit' => 'days',
        ])->assertRedirect();
        $this->assertDatabaseHas('business', [
            'id' => $business->id, 'mpesa_failed_cleanup_enabled' => 0, 'mpesa_failed_cleanup_minutes' => 1440,
        ]);
    }

    public function test_automatic_cleanup_deletes_only_aged_unlinked_failed_payments_for_enabled_businesses(): void
    {
        [$business, $user, $first] = $this->fixture();
        [$otherBusiness, , $otherLocation] = $this->fixture();
        DB::table('business')->where('id', $business->id)->update([
            'mpesa_failed_cleanup_enabled' => true, 'mpesa_failed_cleanup_minutes' => 30,
        ]);
        $make = function ($reference, $extra = []) use ($business, $first) {
            $payment = MpesaPayment::create(array_merge([
                'business_id' => $business->id, 'pos_location_id' => $first, 'phone_number' => '254712345678',
                'amount' => 50, 'payment_type' => 'sell', 'transaction_status' => 'failed',
                'account_reference' => $reference, 'checkout_request_id' => 'CLEANUP-'.$reference,
            ], $extra));
            DB::table('mpesa_payments')->where('id', $payment->id)->update(['updated_at' => now()->subMinutes(31)]);
            return $payment;
        };
        $deleted = $make('OLD-FAILED');
        $fresh = $make('FRESH-FAILED');
        DB::table('mpesa_payments')->where('id', $fresh->id)->update(['updated_at' => now()->subMinutes(29)]);
        $justFailed = $make('JUST-FAILED', ['transaction_status' => 'pending']);
        $justFailed->update(['transaction_status' => 'failed']);
        $missingUpdateTime = $make('MISSING-UPDATE-TIME');
        DB::table('mpesa_payments')->where('id', $missingUpdateTime->id)->update(['updated_at' => null]);
        $paid = $make('PAID', ['transaction_status' => 'paid']);
        $receipt = $make('RECEIPT', ['mpesa_receipt_number' => 'CLEANUPREC1']);
        $settled = $make('SETTLED', ['paid_at' => now()]);
        $consumed = $make('CONSUMED', ['consumed_at' => now()]);
        $c2b = $make('C2B', ['c2b_receipt_id' => 'CLEANUPC2B']);
        $pendingLink = $make('PENDING-LINK');
        $confirmationLink = $make('CONFIRMATION-LINK');
        $transactionLink = $make('TRANSACTION-LINK');
        $subscription = \App\Subscription::create([
            'user_id' => $user->id, 'plan_name' => 'Monthly', 'billing_cycle' => 'monthly',
            'amount' => 50, 'start_date' => now(), 'end_date' => now()->addMonth(),
            'status' => 'pending', 'pending_mpesa_payment_id' => $pendingLink->id,
        ]);
        $directSubscription = $make('DIRECT-SUBSCRIPTION', ['subscription_id' => $subscription->id]);
        $parent = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'HO', 'shortcode' => '7056023',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        \App\PosC2bParentConfirmation::create([
            'parent_id' => $parent->id, 'receipt' => 'CLEANUPCONF1', 'recipient' => '7056023',
            'amount' => 50, 'paid_at' => now(), 'status' => 'duplicate', 'mpesa_payment_id' => $confirmationLink->id,
        ]);
        $sale = \App\Transaction::create([
            'business_id' => $business->id, 'location_id' => $first, 'type' => 'sell',
            'status' => 'final', 'payment_status' => 'paid', 'transaction_date' => now(),
            'total_before_tax' => 50, 'final_total' => 50, 'created_by' => $user->id,
        ]);
        $sale->payment_lines()->create([
            'business_id' => $business->id, 'method' => 'cash', 'amount' => 50,
            'transaction_no' => $transactionLink->checkout_request_id, 'paid_on' => now(), 'created_by' => $user->id,
        ]);
        $other = $make('DISABLED-BUSINESS', ['business_id' => $otherBusiness->id, 'pos_location_id' => $otherLocation]);
        for ($i = 0; $i < 100; $i++) {
            $lastDeleted = $make('BATCH-'.$i);
        }

        $this->artisan('mpesa:prune-failed')->assertExitCode(0);
        $this->assertDatabaseMissing('mpesa_payments', ['id' => $deleted->id]);
        $this->assertDatabaseMissing('mpesa_payments', ['id' => $lastDeleted->id]);
        foreach ([$fresh, $justFailed, $missingUpdateTime, $paid, $receipt, $settled, $consumed, $c2b, $pendingLink, $confirmationLink, $transactionLink, $directSubscription, $other] as $protected) {
            $this->assertDatabaseHas('mpesa_payments', ['id' => $protected->id]);
        }

        DB::table('business')->where('id', $business->id)->update(['mpesa_failed_cleanup_enabled' => false]);
        DB::table('mpesa_payments')->where('id', $fresh->id)->update(['updated_at' => now()->subDay()]);
        $this->artisan('mpesa:prune-failed')->assertExitCode(0);
        $this->assertDatabaseHas('mpesa_payments', ['id' => $fresh->id]);
    }

    public function test_automatic_cleanup_uses_one_day_default_retention(): void
    {
        $this->travelTo(now()->startOfSecond());
        [$business, , $first] = $this->fixture();
        DB::table('business')->where('id', $business->id)->update(['mpesa_failed_cleanup_enabled' => true]);
        $payments = [];
        foreach (['AT-DAY' => now()->subDay(), 'BEFORE-DAY' => now()->subDay()->addSecond()] as $reference => $updatedAt) {
            $payment = MpesaPayment::create([
                'business_id' => $business->id, 'pos_location_id' => $first, 'phone_number' => '254712345678',
                'amount' => 50, 'payment_type' => 'sell', 'transaction_status' => 'failed', 'account_reference' => $reference,
            ]);
            DB::table('mpesa_payments')->where('id', $payment->id)->update(['updated_at' => $updatedAt]);
            $payments[$reference] = $payment;
        }

        $this->artisan('mpesa:prune-failed')->assertExitCode(0);
        $this->assertDatabaseMissing('mpesa_payments', ['id' => $payments['AT-DAY']->id]);
        $this->assertDatabaseHas('mpesa_payments', ['id' => $payments['BEFORE-DAY']->id]);
    }

    public function test_automatic_cleanup_respects_one_minute_retention(): void
    {
        $this->travelTo(now()->startOfSecond());
        [$business, , $first] = $this->fixture();
        DB::table('business')->where('id', $business->id)->update([
            'mpesa_failed_cleanup_enabled' => true, 'mpesa_failed_cleanup_minutes' => 1,
        ]);
        $payments = [];
        foreach (['AT-MINUTE' => now()->subMinute(), 'BEFORE-MINUTE' => now()->subSeconds(59)] as $reference => $updatedAt) {
            $payment = MpesaPayment::create([
                'business_id' => $business->id, 'pos_location_id' => $first, 'phone_number' => '254712345678',
                'amount' => 50, 'payment_type' => 'sell', 'transaction_status' => 'failed', 'account_reference' => $reference,
            ]);
            DB::table('mpesa_payments')->where('id', $payment->id)->update(['updated_at' => $updatedAt]);
            $payments[$reference] = $payment;
        }

        $this->artisan('mpesa:prune-failed')->assertExitCode(0);
        $this->assertDatabaseMissing('mpesa_payments', ['id' => $payments['AT-MINUTE']->id]);
        $this->assertDatabaseHas('mpesa_payments', ['id' => $payments['BEFORE-MINUTE']->id]);
    }

    public function test_parent_settings_shows_empty_states_when_no_accounts_or_payments_exist(): void
    {
        [$business, $user, $location] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$location));
        Route::middleware('web')->get('/test-empty-parent-settings', [\App\Http\Controllers\PosC2bParentController::class, 'index']);

        $this->actingAs($user)->withSession(['user.business_id' => $business->id])
            ->get('/test-empty-parent-settings')->assertOk()
            ->assertSee(__('payment.c2b_parent_empty'))
            ->assertSee(__('payment.c2b_parent_none_held'))
            ->assertSee(__('payment.c2b_parent_safety_title'))
            ->assertSee(__('payment.c2b_parent_help'))
            ->assertSee('<details class="c2b-help">', false)
            ->assertSee('href="#c2b-add-parent"', false);
    }

    public function test_parent_registration_uses_each_parents_own_encrypted_credentials(): void
    {
        [$business, $user, $location] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$location));
        $first = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'First', 'shortcode' => '7056023',
            'consumer_key' => 'first-key', 'consumer_secret' => 'first-secret', 'manually_registered_at' => now(),
        ]);
        $second = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'Second', 'shortcode' => '7056024',
            'consumer_key' => 'second-key', 'consumer_secret' => 'second-secret',
        ]);
        $first->mappings()->create(['location_id' => $location, 'shortcode' => '7573199']);
        \App\PosC2bParentConfirmation::create([
            'parent_id' => $first->id, 'receipt' => 'HELDTEST01', 'recipient' => '7056023',
            'amount' => 150, 'paid_at' => now(), 'status' => 'held',
        ]);
        $this->assertNotSame('first-key', DB::table('pos_c2b_parents')->where('id', $first->id)->value('consumer_key'));
        config(['mpesa.consumer_key' => 'default-key', 'mpesa.consumer_secret' => 'default-secret']);
        \Illuminate\Support\Facades\URL::forceScheme('https');
        Route::middleware('web')->post('/test-parent-register/{parent}', [\App\Http\Controllers\PosC2bParentController::class, 'register']);
        Route::middleware('web')->get('/test-parent-settings', [\App\Http\Controllers\PosC2bParentController::class, 'index']);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'test-token']),
            'https://api.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::sequence()
                ->push(['ResponseCode' => '0'])
                ->push(['ResponseCode' => '00000000', 'ResponseDescription' => 'Success']),
        ]);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id]);
        $this->get('https://localhost/test-parent-settings')->assertOk()
            ->assertSee('7056023')->assertSee('7573199')->assertSee('HELDTEST01')
            ->assertSee(__('payment.c2b_parent_manual_registration'))
            ->assertSee(__('payment.c2b_parent_not_registered'))
            ->assertSee(__('payment.c2b_parent_delete'))
            ->assertSee(__('payment.c2b_parent_delete_confirm'))
            ->assertDontSee('first-secret')->assertDontSee('first-key');
        $this->post('https://localhost/test-parent-register/'.$first->id)->assertRedirect();
        $this->post('https://localhost/test-parent-register/'.$second->id)->assertRedirect();
        foreach ([$first, $second] as $parent) {
            Http::assertSent(fn ($request) => str_contains($request->url(), '/oauth/')
                && $request->hasHeader('Authorization', 'Basic '.base64_encode($parent->consumer_key.':'.$parent->consumer_secret)));
            Http::assertSent(fn ($request) => str_contains($request->url(), '/registerurl')
                && $request['ShortCode'] === $parent->shortcode
                && $request['ResponseType'] === 'Completed'
                && str_contains($request['ConfirmationURL'], '/c2b/parent/'.$parent->id.'/confirmation')
                && str_contains($request['ConfirmationURL'], 'signature='));
            $this->assertNotNull($parent->fresh()->registered_at);
        }
        $this->get('https://localhost/test-parent-settings')->assertOk()
            ->assertSee(__('payment.c2b_parent_registered_at'))
            ->assertDontSee(__('payment.c2b_parent_manual_registration'));
        $third = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'Third', 'shortcode' => '7056025',
            'consumer_key' => 'third-key', 'consumer_secret' => 'third-secret',
        ]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'test-token']),
            'https://api.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::response([
                'errorCode' => '400.003.02', 'requestId' => 'request-123',
                'errorMessage' => 'Bad Request - Kindly use your own ShortCode https://example.test/?signature=secret',
            ], 400),
        ]);
        \Illuminate\Support\Facades\Log::shouldReceive('warning')->once()->with(
            'Safaricom parent C2B registration failed.',
            [
                'parent_id' => $third->id, 'exception' => \Illuminate\Http\Client\RequestException::class,
                'status' => 400, 'safaricom_error_code' => '400.003.02',
                'safaricom_request_id' => 'request-123',
                'safaricom_error_message' => 'Bad Request - Kindly use your own ShortCode [redacted URL]',
            ]
        );
        $this->postJson('https://localhost/test-parent-register/'.$third->id)
            ->assertUnprocessable()->assertJsonValidationErrors('registration');
        $this->assertNull($third->fresh()->registered_at);
        \Illuminate\Support\Facades\URL::forceScheme(null);
    }

    public function test_parent_registration_accepts_safaricom_eight_digit_success_code_only(): void
    {
        [$business, $user, $location] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$location));
        $parent = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'HO', 'shortcode' => '7056023',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        $other = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'Other', 'shortcode' => '7056024',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        \Illuminate\Support\Facades\URL::forceScheme('https');
        Route::middleware('web')->post('/test-parent-response/{parent}', [\App\Http\Controllers\PosC2bParentController::class, 'register']);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'test-token']),
            'https://api.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::sequence()
                ->push(['ResponseCode' => '00000000', 'ResponseDescription' => 'Success'])
                ->push(['ResponseCode' => '00000001', 'ResponseDescription' => 'Success']),
        ]);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id]);
        $this->post('https://localhost/test-parent-response/'.$parent->id)->assertRedirect()
            ->assertSessionHas('status.success', 1);
        $this->assertNotNull($parent->fresh()->registered_at);
        $this->postJson('https://localhost/test-parent-response/'.$other->id)
            ->assertUnprocessable()->assertJsonValidationErrors('registration');
        $this->assertNull($other->fresh()->registered_at);
        \Illuminate\Support\Facades\URL::forceScheme(null);
    }

    public function test_unconfirmed_parent_registration_logs_safe_response_details_without_marking_it_registered(): void
    {
        [$business, $user, $location] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$location));
        $parent = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'HO', 'shortcode' => '7056023',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        \Illuminate\Support\Facades\URL::forceScheme('https');
        Route::middleware('web')->post('/test-parent-unconfirmed/{parent}', [\App\Http\Controllers\PosC2bParentController::class, 'register']);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'test-token']),
            'https://api.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::response([
                'ConversationID' => 'AG_123', 'OriginatorCoversationID' => '123-456-1',
                'ResponseDescription' => 'Unconfirmed https://example.test/?signature=secret token=secret',
            ]),
        ]);
        \Illuminate\Support\Facades\Log::shouldReceive('warning')->once()->with(
            'Safaricom C2B registration returned an unconfirmed response.',
            [
                'status' => 200, 'response_is_json_structured' => true,
                'safaricom_conversation_id' => 'AG_123', 'safaricom_originator_conversation_id' => '123-456-1',
                'safaricom_response_description' => 'Unconfirmed [redacted URL] token=[redacted]',
            ]
        );
        \Illuminate\Support\Facades\Log::shouldReceive('warning')->once()->with(
            'Safaricom did not confirm parent C2B registration.', ['parent_id' => $parent->id]
        );
        $this->actingAs($user)->withSession(['user.business_id' => $business->id])
            ->postJson('https://localhost/test-parent-unconfirmed/'.$parent->id)
            ->assertUnprocessable()
            ->assertJsonPath('errors.registration.0', __('payment.c2b_parent_registration_unconfirmed'));
        $this->assertNull($parent->fresh()->registered_at);
        \Illuminate\Support\Facades\URL::forceScheme(null);
    }

    public function test_unused_parent_can_be_deleted_only_with_access_to_all_mapped_branches(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        $parent = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'HO', 'shortcode' => '7056023',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        $parent->mappings()->create(['location_id' => $first, 'shortcode' => '7573199']);
        $parent->mappings()->create(['location_id' => $second, 'shortcode' => '7573201']);
        Route::middleware('web')->delete('/test-delete-parent/{parent}', [\App\Http\Controllers\PosC2bParentController::class, 'destroy']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id]);

        $this->deleteJson('/test-delete-parent/'.$parent->id)
            ->assertUnprocessable()->assertJsonValidationErrors('parent');
        $this->assertDatabaseHas('pos_c2b_parents', ['id' => $parent->id]);
        $this->assertSame(2, $parent->mappings()->count());

        $user->givePermissionTo(Permission::findOrCreate('location.'.$second));
        $this->delete('/test-delete-parent/'.$parent->id)->assertRedirect(route('business.pos-c2b-parents.index'));
        $this->assertDatabaseMissing('pos_c2b_parents', ['id' => $parent->id]);
        $this->assertDatabaseMissing('pos_c2b_parent_mappings', ['parent_id' => $parent->id]);
    }

    public function test_parent_with_payment_history_or_from_another_business_cannot_be_deleted(): void
    {
        [$business, $user, $location] = $this->fixture();
        [$otherBusiness] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$location));
        $parent = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'HO', 'shortcode' => '7056023',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        $parent->mappings()->create(['location_id' => $location, 'shortcode' => '7573199']);
        \App\PosC2bParentConfirmation::create([
            'parent_id' => $parent->id, 'receipt' => 'HELDTEST02', 'recipient' => '7056023',
            'amount' => 1, 'paid_at' => now(), 'status' => 'held',
        ]);
        $other = \App\PosC2bParent::create([
            'business_id' => $otherBusiness->id, 'name' => 'Other', 'shortcode' => '7056024',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        Route::middleware('web')->delete('/test-delete-parent/{parent}', [\App\Http\Controllers\PosC2bParentController::class, 'destroy']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id]);

        $this->deleteJson('/test-delete-parent/'.$parent->id)
            ->assertUnprocessable()->assertJsonValidationErrors('parent');
        $this->deleteJson('/test-delete-parent/'.$other->id)->assertForbidden();
        $this->assertDatabaseHas('pos_c2b_parents', ['id' => $parent->id]);
        $this->assertDatabaseHas('pos_c2b_parent_mappings', ['parent_id' => $parent->id]);
        $this->assertDatabaseHas('pos_c2b_parent_confirmations', ['parent_id' => $parent->id, 'receipt' => 'HELDTEST02']);
        $this->assertDatabaseHas('pos_c2b_parents', ['id' => $other->id]);
    }

    public function test_parent_callbacks_route_mapped_receipts_and_hold_unknown_or_parent_recipients(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        $user->givePermissionTo(Permission::findOrCreate('sell.create'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$second));
        $parent = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'HO', 'shortcode' => '7056023',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        $parent->mappings()->create(['location_id' => $first, 'shortcode' => '7579199']);
        $url = \Illuminate\Support\Facades\URL::signedRoute('pos.c2b.parent.confirmation', ['parent' => $parent->id]);
        $data = [
            'TransID' => 'PARENT001', 'TransAmount' => '150.00', 'BusinessShortCode' => '7579199',
            'TransTime' => now()->format('YmdHis'), 'MSISDN' => '2547 ***** 126', 'FirstName' => 'Jane',
        ];
        $this->postJson(route('pos.c2b.parent.confirmation', $parent->id), $data)->assertForbidden();
        $this->postJson($url, $data)->assertOk();
        $this->postJson($url, $data)->assertOk();
        $this->assertDatabaseHas('mpesa_payments', [
            'business_id' => $business->id, 'pos_location_id' => $first,
            'c2b_receipt_id' => 'PARENT001', 'phone_number' => '2547 ***** 126',
        ]);
        $this->assertSame(1, MpesaPayment::where('mpesa_receipt_number', 'PARENT001')->count());
        $data['TransAmount'] = '151.00';
        $this->postJson($url, $data)->assertOk();
        $data['TransAmount'] = '150.00';
        $data['TransID'] = 'PARENT002';
        $data['BusinessShortCode'] = '7056023';
        unset($data['MSISDN']);
        $this->postJson($url, $data)->assertOk();
        $held = \App\PosC2bParentConfirmation::where('receipt', 'PARENT002')->firstOrFail();
        $this->assertSame('held', $held->status);
        $this->assertDatabaseMissing('mpesa_payments', ['mpesa_receipt_number' => 'PARENT002']);
        Route::middleware('web')->get('/test-parent-receipts', [\App\Http\Controllers\PosMpesaC2bController::class, 'receipts']);
        Route::middleware('web')->post('/test-parent-assign/{confirmation}', [\App\Http\Controllers\PosC2bParentController::class, 'assign']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id]);
        $this->getJson('/test-parent-receipts?location_id='.$second.'&amount=150')->assertJsonCount(0, 'receipts');
        $this
            ->post('/test-parent-assign/'.$held->id, ['location_id' => $second])->assertRedirect();
        $this->assertDatabaseHas('pos_c2b_parent_confirmations', [
            'id' => $held->id, 'status' => 'matched', 'location_id' => $second, 'assigned_by' => $user->id,
        ]);
        $this->assertDatabaseHas('mpesa_payments', [
            'mpesa_receipt_number' => 'PARENT002', 'pos_location_id' => $second, 'phone_number' => '',
        ]);
        $this->getJson('/test-parent-receipts?location_id='.$second.'&amount=150')->assertJsonCount(1, 'receipts');
    }

    public function test_parent_mapping_and_held_assignment_respect_branch_authorization_and_conflicts(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        $parent = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'HO', 'shortcode' => '7056023',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        Route::middleware('web')->post('/test-parent-map/{parent}', [\App\Http\Controllers\PosC2bParentController::class, 'map']);
        Route::middleware('web')->post('/test-parent-assign/{confirmation}', [\App\Http\Controllers\PosC2bParentController::class, 'assign']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id]);
        $this->postJson('/test-parent-map/'.$parent->id, [
            'location_id' => $first, 'shortcode' => '7056023',
        ])->assertUnprocessable()->assertJsonValidationErrors('shortcode');
        $this->postJson('/test-parent-map/'.$parent->id, [
            'location_id' => $second, 'shortcode' => '7573201',
        ])->assertNotFound();
        $this->postJson('/test-parent-map/'.$parent->id, [
            'location_id' => $first, 'shortcode' => '7579199',
        ])->assertRedirect();
        $url = \Illuminate\Support\Facades\URL::signedRoute('pos.c2b.parent.confirmation', ['parent' => $parent->id]);
        $data = [
            'TransID' => 'CONFLICT001', 'TransAmount' => '150.00', 'BusinessShortCode' => '9999999',
            'TransTime' => now()->format('YmdHis'), 'MSISDN' => '254712345678',
        ];
        $this->postJson($url, $data)->assertOk();
        $held = \App\PosC2bParentConfirmation::where('receipt', 'CONFLICT001')->firstOrFail();
        $this->postJson('/test-parent-assign/'.$held->id, ['location_id' => $second])->assertNotFound();
        $existing = MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $second,
            'phone_number' => '254712345678', 'amount' => 150, 'payment_type' => 'sell',
            'account_reference' => 'OTHER-BRANCH', 'transaction_status' => 'paid',
            'mpesa_receipt_number' => 'CONFLICT001',
        ]);
        $this->postJson('/test-parent-assign/'.$held->id, ['location_id' => $first])
            ->assertRedirect();
        $this->assertSame('duplicate', $held->fresh()->status);
        $this->assertSame($existing->id, $held->fresh()->mpesa_payment_id);
        $this->assertSame(1, MpesaPayment::where('mpesa_receipt_number', 'CONFLICT001')->count());
    }

    public function test_parent_duplicate_is_not_held_even_for_unmapped_or_conflicting_details(): void
    {
        [$business, , $first] = $this->fixture();
        $parent = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'HO', 'shortcode' => '7056023',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        $existing = MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $first, 'phone_number' => '254712345678',
            'amount' => 150, 'payment_type' => 'sell', 'account_reference' => 'EXISTING-STK',
            'transaction_status' => 'paid', 'mpesa_receipt_number' => 'EXISTING001',
        ]);
        $url = \Illuminate\Support\Facades\URL::signedRoute('pos.c2b.parent.confirmation', ['parent' => $parent->id]);
        $data = [
            'TransID' => 'EXISTING001', 'TransAmount' => '151.00', 'BusinessShortCode' => '7056023',
            'TransTime' => now()->format('YmdHis'), 'MSISDN' => '254712345678',
        ];
        $this->postJson($url, $data)->assertOk();
        $this->postJson($url, $data)->assertOk();
        $this->assertDatabaseHas('pos_c2b_parent_confirmations', [
            'receipt' => 'EXISTING001', 'status' => 'duplicate', 'mpesa_payment_id' => $existing->id,
        ]);
        $this->assertSame(1, MpesaPayment::where('mpesa_receipt_number', 'EXISTING001')->count());
        $this->assertNull($existing->fresh()->consumed_by_transaction_id);
    }

    public function test_held_parent_callback_becomes_duplicate_when_stk_arrives_later(): void
    {
        [$business, $user, $first] = $this->fixture();
        $parent = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'HO', 'shortcode' => '7056023',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        $url = \Illuminate\Support\Facades\URL::signedRoute('pos.c2b.parent.confirmation', ['parent' => $parent->id]);
        foreach ([MpesaController::class, \App\Http\Controllers\MpesaCallbackController::class] as $index => $controller) {
            $receipt = 'HELDSTK00'.$index;
            $this->postJson($url, [
                'TransID' => $receipt, 'TransAmount' => '150.00', 'BusinessShortCode' => '7056023',
                'TransTime' => now()->format('YmdHis'), 'MSISDN' => '254712345678',
            ])->assertOk();
            $payment = MpesaPayment::create([
                'business_id' => $business->id, 'user_id' => $user->id, 'pos_location_id' => $first,
                'phone_number' => '254712345678', 'amount' => 150, 'payment_type' => 'sell',
                'account_reference' => 'HELD-STK-'.$index, 'transaction_status' => 'pending',
                'merchant_request_id' => 'held-merchant-'.$index, 'checkout_request_id' => 'held-checkout-'.$index,
            ]);
            $body = ['Body' => ['stkCallback' => [
                'MerchantRequestID' => 'held-merchant-'.$index, 'CheckoutRequestID' => 'held-checkout-'.$index,
                'ResultCode' => 0, 'ResultDesc' => 'Success', 'CallbackMetadata' => ['Item' => [
                    ['Name' => 'Amount', 'Value' => 150], ['Name' => 'PhoneNumber', 'Value' => '254712345678'],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt],
                ]],
            ]]];
            $request = \Illuminate\Http\Request::create('/test', 'POST', [], [], [],
                ['CONTENT_TYPE' => 'application/json'], json_encode($body));
            $this->assertSame(200, app($controller)->handleCallback($request)->getStatusCode());
            $this->assertDatabaseHas('pos_c2b_parent_confirmations', [
                'receipt' => $receipt, 'status' => 'duplicate', 'mpesa_payment_id' => $payment->id,
            ]);
            $this->assertNull($payment->fresh()->consumed_by_transaction_id);
        }
    }

    public function test_held_parent_callback_becomes_duplicate_when_branch_callback_arrives_later(): void
    {
        [$business, , $first] = $this->fixture();
        $parent = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'HO', 'shortcode' => '7056023',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        DB::table('business_locations')->where('id', $first)->update(['pos_mpesa_c2b_shortcode' => '5426425']);
        $data = [
            'TransID' => 'HELDBRANCH01', 'TransAmount' => '150.00', 'BusinessShortCode' => '7056023',
            'TransTime' => now()->format('YmdHis'), 'MSISDN' => '254712345678',
        ];
        $parentUrl = \Illuminate\Support\Facades\URL::signedRoute('pos.c2b.parent.confirmation', ['parent' => $parent->id]);
        $this->postJson($parentUrl, $data)->assertOk();
        $this->assertDatabaseHas('pos_c2b_parent_confirmations', ['receipt' => 'HELDBRANCH01', 'status' => 'held']);
        $data['BusinessShortCode'] = '5426425';
        $branchUrl = \Illuminate\Support\Facades\URL::signedRoute('pos.c2b.confirmation', ['location' => $first]);
        $this->postJson($branchUrl, $data)->assertOk();
        $payment = MpesaPayment::where('mpesa_receipt_number', 'HELDBRANCH01')->firstOrFail();
        $this->assertDatabaseHas('pos_c2b_parent_confirmations', [
            'receipt' => 'HELDBRANCH01', 'status' => 'duplicate', 'mpesa_payment_id' => $payment->id,
        ]);
        $this->assertNull($payment->consumed_by_transaction_id);
    }

    public function test_parent_and_stk_receipts_cannot_be_recorded_twice_in_either_order(): void
    {
        [$business, $user, $first] = $this->fixture();
        $parent = \App\PosC2bParent::create([
            'business_id' => $business->id, 'name' => 'HO', 'shortcode' => '7056023',
            'consumer_key' => 'key', 'consumer_secret' => 'secret',
        ]);
        $parent->mappings()->create(['location_id' => $first, 'shortcode' => '7579199']);
        $url = \Illuminate\Support\Facades\URL::signedRoute('pos.c2b.parent.confirmation', ['parent' => $parent->id]);
        $data = [
            'TransID' => 'PARENTSTK01', 'TransAmount' => '150.00', 'BusinessShortCode' => '7579199',
            'TransTime' => now()->format('YmdHis'), 'MSISDN' => '254712345678',
        ];
        $this->postJson($url, $data)->assertOk();
        foreach ([MpesaController::class, \App\Http\Controllers\MpesaCallbackController::class] as $index => $controller) {
            $payment = MpesaPayment::create([
                'business_id' => $business->id, 'user_id' => $user->id, 'pos_location_id' => $first,
                'phone_number' => '254712345678', 'amount' => 150, 'payment_type' => 'sell',
                'account_reference' => 'PARENT-DUP-'.$index, 'transaction_status' => 'pending',
                'merchant_request_id' => 'dup-merchant-'.$index, 'checkout_request_id' => 'dup-checkout-'.$index,
            ]);
            $body = ['Body' => ['stkCallback' => [
                'MerchantRequestID' => 'dup-merchant-'.$index, 'CheckoutRequestID' => 'dup-checkout-'.$index,
                'ResultCode' => 0, 'ResultDesc' => 'Success', 'CallbackMetadata' => ['Item' => [
                    ['Name' => 'Amount', 'Value' => 150],
                    ['Name' => 'PhoneNumber', 'Value' => '254712345678'],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => 'PARENTSTK01'],
                ]],
            ]]];
            $request = \Illuminate\Http\Request::create('/test', 'POST', [], [], [],
                ['CONTENT_TYPE' => 'application/json'], json_encode($body));
            $this->assertSame(409, app($controller)->handleCallback($request)->getStatusCode());
            $this->assertSame('pending', $payment->fresh()->transaction_status);
        }
        $this->assertSame(1, MpesaPayment::where('mpesa_receipt_number', 'PARENTSTK01')->count());
        $sale = \App\Transaction::create([
            'business_id' => $business->id, 'location_id' => $first, 'type' => 'sell',
            'status' => 'final', 'payment_status' => 'paid', 'transaction_date' => now(),
            'total_before_tax' => 150, 'final_total' => 150, 'created_by' => $user->id,
        ]);
        $stk = MpesaPayment::create([
            'business_id' => $business->id, 'user_id' => $user->id, 'pos_location_id' => $first,
            'phone_number' => '254712345678', 'amount' => 150, 'payment_type' => 'sell',
            'account_reference' => 'STK-BEFORE-PARENT', 'transaction_status' => 'paid',
            'mpesa_receipt_number' => 'PARENTSTK02', 'consumed_by_transaction_id' => $sale->id,
            'consumed_at' => now(),
        ]);
        $data['TransID'] = 'PARENTSTK02';
        $this->postJson($url, $data)->assertOk();
        $this->assertDatabaseHas('pos_c2b_parent_confirmations', [
            'receipt' => 'PARENTSTK02', 'status' => 'duplicate', 'mpesa_payment_id' => $stk->id,
        ]);
        $this->assertSame(1, MpesaPayment::where('mpesa_receipt_number', 'PARENTSTK02')->count());
        $this->assertEquals($sale->id, $stk->fresh()->consumed_by_transaction_id);
        $user->givePermissionTo(Permission::findOrCreate('sell.create'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        Route::middleware('web')->get('/test-stk-duplicate-receipts', [\App\Http\Controllers\PosMpesaC2bController::class, 'receipts']);
        $this->actingAs($user)->getJson('/test-stk-duplicate-receipts?location_id='.$first.'&search=PARENTSTK02')
            ->assertOk()->assertJsonCount(0, 'receipts');
    }

    public function test_c2b_callbacks_require_signed_urls_and_store_branch_receipts_once(): void
    {
        [$business, , $first, $second] = $this->fixture();
        DB::table('business_locations')->where('id', $first)->update(['pos_mpesa_c2b_shortcode' => '5426425']);
        $data = [
            'TransID' => 'C2BTEST001', 'TransAmount' => '150.00', 'BusinessShortCode' => '5426425',
            'TransTime' => '20261207065000', 'MSISDN' => '254712345678', 'FirstName' => 'Customer',
        ];
        $url = \Illuminate\Support\Facades\URL::signedRoute('pos.mpesa.c2b.confirmation', ['location' => $first]);
        $this->postJson(route('pos.mpesa.c2b.confirmation', $first), $data)->assertForbidden();
        $validation = \Illuminate\Support\Facades\URL::signedRoute('pos.mpesa.c2b.validation', ['location' => $first]);
        $this->postJson($validation, $data)->assertOk()->assertJson(['ResultCode' => 0]);
        $this->assertDatabaseMissing('mpesa_payments', ['mpesa_receipt_number' => 'C2BTEST001']);
        $this->postJson($url, $data)->assertOk()->assertJson(['ResultCode' => 0]);
        $this->postJson($url, $data)->assertOk();
        $this->assertSame(1, MpesaPayment::where('mpesa_receipt_number', 'C2BTEST001')->count());
        $this->assertDatabaseHas('mpesa_payments', [
            'business_id' => $business->id, 'pos_location_id' => $first,
            'c2b_receipt_id' => 'C2BTEST001', 'transaction_status' => 'paid', 'amount' => 150,
        ]);
        $data['TransAmount'] = '151.00';
        $this->postJson($url, $data)->assertUnprocessable();
        $wrongBranch = \Illuminate\Support\Facades\URL::signedRoute('pos.mpesa.c2b.confirmation', ['location' => $second]);
        $this->postJson($wrongBranch, $data)->assertUnprocessable();
        $this->assertSame(1, MpesaPayment::whereNotNull('c2b_receipt_id')->count());
    }

    public function test_pos_stk_callbacks_store_safaricom_names_with_the_matching_receipt_when_supplied(): void
    {
        [$business, $user] = $this->fixture();
        foreach ([MpesaController::class, \App\Http\Controllers\MpesaCallbackController::class] as $index => $controller) {
            $payment = MpesaPayment::create([
                'business_id' => $business->id, 'user_id' => $user->id,
                'phone_number' => '254712345678', 'amount' => 15,
                'account_reference' => 'STK-NAME-'.$index, 'payment_type' => 'sell',
                'merchant_request_id' => 'merchant-'.$index, 'checkout_request_id' => 'checkout-'.$index,
                'transaction_status' => 'pending',
            ]);
            $callback = function (array $additionalItems, ?string $receipt = null) use ($controller, $index) {
                $receipt = $receipt ?? 'TESTRECEIPT'.$index;
                $body = ['Body' => ['stkCallback' => [
                    'MerchantRequestID' => 'merchant-'.$index, 'CheckoutRequestID' => 'checkout-'.$index,
                    'ResultCode' => 0, 'ResultDesc' => 'Success',
                    'CallbackMetadata' => ['Item' => array_merge([
                        ['Name' => 'Amount', 'Value' => 15],
                        ['Name' => 'PhoneNumber', 'Value' => '254712345678'],
                        ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt],
                    ], $additionalItems)],
                ]]];
                $request = \Illuminate\Http\Request::create(
                    '/test-mpesa-callback', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body)
                );

                return app($controller)->handleCallback($request);
            };
            $this->assertSame(200, $callback([])->getStatusCode());
            $this->assertNull($payment->fresh()->payer_name);
            $this->assertSame('TESTRECEIPT'.$index, $payment->fresh()->mpesa_receipt_number);
            $name = [
                ['Name' => 'FirstName', 'Value' => '  Jane '],
                ['Name' => 'MiddleName', 'Value' => 'A'],
                ['Name' => 'LastName', 'Value' => 'Doe'],
            ];
            $this->assertSame(200, $callback($name)->getStatusCode());
            $this->assertSame('Jane A Doe', $payment->fresh()->payer_name);
            $this->assertSame(200, $callback([])->getStatusCode());
            $this->assertSame('Jane A Doe', $payment->fresh()->payer_name);
            $callback([['Name' => 'FirstName', 'Value' => 'Other']], 'WRONGRECEIPT');
            $this->assertSame('Jane A Doe', $payment->fresh()->payer_name);
            $this->assertSame('TESTRECEIPT'.$index, $payment->fresh()->mpesa_receipt_number);
        }
    }

    public function test_later_c2b_confirmation_fills_missing_stk_payer_name_without_creating_a_second_receipt(): void
    {
        [$business, $user, $first] = $this->fixture();
        DB::table('business_locations')->where('id', $first)->update(['pos_mpesa_c2b_shortcode' => '5426425']);
        $payment = MpesaPayment::create([
            'business_id' => $business->id, 'user_id' => $user->id, 'pos_location_id' => $first,
            'phone_number' => '254712345678', 'amount' => 150, 'payment_type' => 'sell',
            'account_reference' => 'STK-C2B-MATCH', 'mpesa_receipt_number' => 'STKMATCH01',
            'transaction_status' => 'paid',
        ]);
        $data = [
            'TransID' => 'STKMATCH01', 'TransAmount' => '151.00', 'BusinessShortCode' => '5426425',
            'TransTime' => '20261207065000', 'MSISDN' => '254712345678',
            'FirstName' => 'Jane', 'LastName' => 'Doe',
        ];
        $url = \Illuminate\Support\Facades\URL::signedRoute('pos.mpesa.c2b.confirmation', ['location' => $first]);
        $this->postJson($url, $data)->assertUnprocessable();
        $this->assertNull($payment->fresh()->payer_name);
        $data['TransAmount'] = '150.00';
        $this->postJson($url, $data)->assertOk();
        $this->assertSame('Jane Doe', $payment->fresh()->payer_name);
        $this->assertNull($payment->fresh()->c2b_receipt_id);
        $this->assertSame(1, MpesaPayment::where('mpesa_receipt_number', 'STKMATCH01')->count());
    }

    public function test_shared_paybill_receipts_are_visible_to_authorized_branches_until_claimed(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('sell.create'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$second));
        DB::table('business_locations')->where('id', $first)->update([
            'pos_mpesa_c2b_shortcode' => '600123', 'pos_c2b_registered_shared' => true,
        ]);
        $data = [
            'TransID' => 'SHARED0001', 'TransAmount' => '15.00', 'BusinessShortCode' => '600123',
            'TransTime' => now()->format('YmdHis'), 'MSISDN' => '2547 ***** 126',
        ];
        $url = \Illuminate\Support\Facades\URL::signedRoute('pos.c2b.confirmation', ['location' => $first]);
        $this->postJson($url, $data)->assertOk();
        $receipt = MpesaPayment::where('mpesa_receipt_number', 'SHARED0001')->firstOrFail();
        $this->assertNull($receipt->pos_location_id);
        $this->assertTrue((bool) $receipt->c2b_shared);
        Route::middleware('web')->get('/test-shared-c2b-receipts', [\App\Http\Controllers\PosMpesaC2bController::class, 'receipts']);
        $this->actingAs($user);
        $this->getJson('http://localhost/test-shared-c2b-receipts?location_id='.$first.'&amount=15')->assertJsonCount(1, 'receipts');
        $this->getJson('http://localhost/test-shared-c2b-receipts?location_id='.$second.'&amount=15')->assertJsonCount(1, 'receipts');
        $this->getJson('http://localhost/test-shared-c2b-receipts?location_id='.$second.'&search=0001')->assertJsonCount(1, 'receipts');
        $receipt->update(['pos_location_id' => $second]);
        $this->getJson('http://localhost/test-shared-c2b-receipts?location_id='.$first.'&amount=15')->assertJsonCount(0, 'receipts');
        $this->getJson('http://localhost/test-shared-c2b-receipts?location_id='.$first.'&search=0001')->assertJsonCount(0, 'receipts');
        $this->postJson($url, $data)->assertOk();
        $this->assertSame(1, MpesaPayment::where('mpesa_receipt_number', 'SHARED0001')->count());
    }

    public function test_successful_stk_callback_saves_the_supplied_name_with_its_receipt(): void
    {
        [$business, $user] = $this->fixture();
        foreach ([MpesaController::class, \App\Http\Controllers\MpesaCallbackController::class] as $index => $controller) {
            $payment = MpesaPayment::create([
                'business_id' => $business->id, 'user_id' => $user->id,
                'phone_number' => '254712345678', 'amount' => 15,
                'account_reference' => 'STK-FIRST-'.$index, 'payment_type' => 'sell',
                'merchant_request_id' => 'merchant-first-'.$index,
                'checkout_request_id' => 'checkout-first-'.$index, 'transaction_status' => 'pending',
            ]);
            $body = ['Body' => ['stkCallback' => [
                'MerchantRequestID' => 'merchant-first-'.$index, 'CheckoutRequestID' => 'checkout-first-'.$index,
                'ResultCode' => 0, 'ResultDesc' => 'Success', 'CallbackMetadata' => ['Item' => [
                    ['Name' => 'Amount', 'Value' => 15],
                    ['Name' => 'PhoneNumber', 'Value' => '254712345678'],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => 'FIRSTRECEIPT'.$index],
                    ['Name' => 'FirstName', 'Value' => 'Jane'],
                    ['Name' => 'LastName', 'Value' => 'Doe'],
                ]],
            ]]];
            $request = \Illuminate\Http\Request::create(
                '/test-mpesa-callback', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body)
            );
            if ($controller === MpesaController::class) {
                $mismatchedBody = $body;
                $mismatchedBody['Body']['stkCallback']['MerchantRequestID'] = 'wrong-merchant';
                $mismatchedRequest = \Illuminate\Http\Request::create(
                    '/test-mpesa-callback', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($mismatchedBody)
                );
                $this->assertSame(409, app($controller)->handleCallback($mismatchedRequest)->getStatusCode());
                $this->assertSame('pending', $payment->fresh()->transaction_status);
                $this->assertNull($payment->fresh()->payer_name);
            }
            $this->assertSame(200, app($controller)->handleCallback($request)->getStatusCode());
            $this->assertSame('paid', $payment->fresh()->transaction_status);
            $this->assertSame('Jane Doe', $payment->fresh()->payer_name);
            $this->assertSame('FIRSTRECEIPT'.$index, $payment->fresh()->mpesa_receipt_number);
        }
    }

    public function test_invalid_or_missing_stk_names_do_not_prevent_payment_confirmation(): void
    {
        [$business, $user] = $this->fixture();
        foreach ([
            [['Name' => 'FirstName', 'Value' => str_repeat('x', 256)]],
            [['Name' => 'FirstName', 'Value' => ['invalid']]],
        ] as $index => $names) {
            $payment = MpesaPayment::create([
                'business_id' => $business->id, 'user_id' => $user->id,
                'phone_number' => '254712345678', 'amount' => 15,
                'account_reference' => 'STK-INVALID-'.$index, 'payment_type' => 'sell',
                'merchant_request_id' => 'merchant-invalid-'.$index,
                'checkout_request_id' => 'checkout-invalid-'.$index, 'transaction_status' => 'pending',
            ]);
            $body = ['Body' => ['stkCallback' => [
                'MerchantRequestID' => 'merchant-invalid-'.$index, 'CheckoutRequestID' => 'checkout-invalid-'.$index,
                'ResultCode' => 0, 'ResultDesc' => 'Success', 'CallbackMetadata' => ['Item' => array_merge([
                    ['Name' => 'Amount', 'Value' => 15],
                    ['Name' => 'PhoneNumber', 'Value' => '254712345678'],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => 'INVALIDNAME'.$index],
                ], $names)],
            ]]];
            $request = \Illuminate\Http\Request::create(
                '/test-mpesa-callback', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body)
            );
            $this->assertSame(200, app(\App\Http\Controllers\MpesaCallbackController::class)->handleCallback($request)->getStatusCode());
            $this->assertSame('paid', $payment->fresh()->transaction_status);
            $this->assertNull($payment->fresh()->payer_name);
        }
    }

    public function test_retrying_a_pos_stk_prompt_does_not_reuse_an_old_payer_name(): void
    {
        [$business, $user, $first] = $this->fixture();
        $payment = MpesaPayment::create([
            'business_id' => $business->id, 'user_id' => $user->id, 'phone_number' => '254712345678',
            'amount' => 15, 'account_reference' => 'STK-RETRY', 'payment_type' => 'sell',
            'transaction_status' => 'failed', 'payer_name' => 'Old Name',
        ]);
        config([
            'mpesa.consumer_key' => 'key', 'mpesa.consumer_secret' => 'secret', 'mpesa.shortcode' => '999999',
            'mpesa.passkey' => 'passkey', 'mpesa.callback' => 'https://pos.test/mpesa/callback',
            'mpesa.shortcode_type' => 'paybill',
        ]);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'token']),
            'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response([
                'ResponseCode' => '0', 'MerchantRequestID' => 'retry-merchant', 'CheckoutRequestID' => 'retry-checkout',
            ]),
        ]);
        Route::middleware('web')->post('/test-stk-name-retry', [MpesaController::class, 'initiatePayment']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id, 'user.id' => $user->id])
            ->postJson('http://localhost/test-stk-name-retry', [
                'payment_type' => 'sell', 'phone' => '0712345678', 'amount' => 15, 'location_id' => $first,
            ])->assertOk();
        $retry = MpesaPayment::where('checkout_request_id', 'retry-checkout')->firstOrFail();
        $this->assertNotSame($payment->id, $retry->id);
        $this->assertSame('Old Name', $payment->fresh()->payer_name);
        $this->assertSame('failed', $payment->fresh()->transaction_status);
        $this->assertNull($retry->payer_name);
        $this->assertSame('pending', $retry->transaction_status);
    }

    public function test_concurrent_pos_cashiers_with_the_same_phone_get_distinct_stk_payments(): void
    {
        [$business, $user, $first] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        config([
            'mpesa.consumer_key' => 'key', 'mpesa.consumer_secret' => 'secret', 'mpesa.shortcode' => '999999',
            'mpesa.passkey' => 'passkey', 'mpesa.callback' => 'https://pos.test/mpesa/callback',
            'mpesa.shortcode_type' => 'paybill',
        ]);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'token']),
            'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::sequence()
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant-a', 'CheckoutRequestID' => 'checkout-a'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant-b', 'CheckoutRequestID' => 'checkout-b']),
        ]);
        Route::middleware('web')->post('/test-concurrent-stk', [MpesaController::class, 'initiatePayment']);
        $session = ['user.business_id' => $business->id, 'user.id' => $user->id];
        $input = ['payment_type' => 'sell', 'phone' => '0712345678', 'amount' => 15, 'location_id' => $first];

        $firstResponse = $this->actingAs($user)->withSession($session)
            ->postJson('http://localhost/test-concurrent-stk', $input)->assertOk();
        $secondResponse = $this->actingAs($user)->withSession($session)
            ->postJson('http://localhost/test-concurrent-stk', $input)->assertOk();

        $this->assertNotSame($firstResponse->json('payment_id'), $secondResponse->json('payment_id'));
        $this->assertNotSame($firstResponse->json('checkout_request_id'), $secondResponse->json('checkout_request_id'));
        $this->assertSame(2, MpesaPayment::where('phone_number', '254712345678')
            ->where('payment_type', 'sell')->count());
    }

    public function test_cashier_only_finds_unused_direct_receipts_for_an_authorized_branch(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        [, , $foreign] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('sell.create'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        Route::middleware('web')->get('/test-c2b-receipts', [\App\Http\Controllers\PosMpesaC2bController::class, 'receipts']);
        $this->actingAs($user);
        foreach ([
            ['id' => 'AVAILABLE1', 'location' => $first, 'type' => 'sell', 'used' => null, 'paid_at' => now()],
            ['id' => 'OLD0000001', 'location' => $first, 'type' => 'sell', 'used' => null, 'paid_at' => now()->subDay()],
            ['id' => 'AMOUNTDIFF', 'location' => $first, 'type' => 'sell', 'used' => null, 'amount' => 20, 'paid_at' => now()],
            ['id' => 'USED000001', 'location' => $first, 'type' => 'sell', 'used' => 999, 'paid_at' => now()],
            ['id' => 'SUB0000001', 'location' => $first, 'type' => 'subscription', 'used' => null, 'paid_at' => now()],
            ['id' => 'OTHER00001', 'location' => $second, 'type' => 'sell', 'used' => null, 'paid_at' => now()],
        ] as $item) {
            MpesaPayment::create([
                'business_id' => $business->id, 'pos_location_id' => $item['location'],
                'phone_number' => '254712345678', 'amount' => $item['amount'] ?? 15,
                'account_reference' => $item['id'], 'c2b_receipt_id' => $item['id'],
                'mpesa_receipt_number' => $item['id'], 'payment_type' => $item['type'],
                'payer_name' => 'Jane Customer',
                'transaction_status' => 'paid', 'consumed_by_transaction_id' => $item['used'],
                'paid_at' => $item['paid_at'],
            ]);
        }
        $this->getJson('http://localhost/test-c2b-receipts?location_id='.$first.'&amount=15')
            ->assertOk()->assertJsonCount(1, 'receipts')->assertJsonPath('receipts.0.mpesa_receipt_number', 'AVAILABLE1')
            ->assertJsonPath('receipts.0.payer_name', 'Jane Customer');
        $this->getJson('http://localhost/test-c2b-receipts?location_id='.$first.'&amount=20')
            ->assertOk()->assertJsonCount(1, 'receipts')->assertJsonPath('receipts.0.mpesa_receipt_number', 'AMOUNTDIFF');
        $this->getJson('http://localhost/test-c2b-receipts?location_id='.$first.'&receipt=available1')
            ->assertOk()->assertJsonCount(1, 'receipts')->assertJsonPath('receipts.0.mpesa_receipt_number', 'AVAILABLE1');
        foreach (['OTHER00001', 'USED000001', 'OLD0000001', 'SUB0000001'] as $receipt) {
            $this->getJson('http://localhost/test-c2b-receipts?location_id='.$first.'&receipt='.$receipt)
                ->assertOk()->assertJsonCount(0, 'receipts');
        }
        $this->getJson('http://localhost/test-c2b-receipts?location_id='.$first.'&receipt=bad')
            ->assertUnprocessable()->assertJsonValidationErrors('receipt');
        $this->getJson('http://localhost/test-c2b-receipts?location_id='.$second.'&amount=15')->assertForbidden();
        $this->getJson('http://localhost/test-c2b-receipts?location_id='.$foreign.'&amount=15')->assertForbidden();
        $this->getJson('http://localhost/test-c2b-receipts?location_id='.$first)
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $role = \Spatie\Permission\Models\Role::findOrCreate('Admin#'.$business->id);
        $user->assignRole($role);
        $this->actingAs($user->fresh())
            ->getJson('http://localhost/test-c2b-receipts?location_id='.$first.'&amount=15')
            ->assertOk()->assertJsonCount(2, 'receipts');
    }

    public function test_combined_receipt_search_matches_full_amount_or_code_without_exposing_unavailable_payments(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('sell.create'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        Route::middleware('web')->get('/test-c2b-search', [\App\Http\Controllers\PosMpesaC2bController::class, 'receipts']);
        foreach ([
            ['id' => 'ABCDEF9999', 'amount' => 180, 'location' => $first],
            ['id' => 'AMOUNTTEST', 'amount' => 1800, 'location' => $first],
            ['id' => 'CODEXX1800', 'amount' => 25, 'location' => $first],
            ['id' => 'USEDXX1800', 'amount' => 25, 'location' => $first, 'used' => 999],
            ['id' => 'OTHERX1800', 'amount' => 1800, 'location' => $second],
            ['id' => 'UNPAID1800', 'amount' => 1800, 'location' => $first, 'status' => 'pending'],
        ] as $item) {
            MpesaPayment::create([
                'business_id' => $business->id, 'pos_location_id' => $item['location'],
                'phone_number' => '254712345678', 'amount' => $item['amount'],
                'account_reference' => $item['id'], 'c2b_receipt_id' => $item['id'],
                'mpesa_receipt_number' => $item['id'], 'payment_type' => 'sell',
                'transaction_status' => $item['status'] ?? 'paid',
                'consumed_by_transaction_id' => $item['used'] ?? null, 'paid_at' => now(),
            ]);
        }
        $this->actingAs($user);
        $this->getJson('/test-c2b-search?location_id='.$first.'&search=180')
            ->assertOk()->assertJsonCount(1, 'receipts')->assertJsonPath('receipts.0.mpesa_receipt_number', 'ABCDEF9999');
        $this->getJson('/test-c2b-search?location_id='.$first.'&search=1800')
            ->assertOk()->assertJsonCount(2, 'receipts')
            ->assertJsonFragment(['mpesa_receipt_number' => 'AMOUNTTEST'])
            ->assertJsonFragment(['mpesa_receipt_number' => 'CODEXX1800']);
        foreach (['codexx1800', 'code', 'xx1800', '1800'] as $term) {
            $this->getJson('/test-c2b-search?location_id='.$first.'&search='.$term)
                ->assertOk()->assertJsonFragment(['mpesa_receipt_number' => 'CODEXX1800']);
        }
        foreach (['abc', '12%25', '0.00'] as $invalid) {
            $this->getJson('/test-c2b-search?location_id='.$first.'&search='.$invalid)
                ->assertUnprocessable()->assertJsonValidationErrors('search');
        }
        $this->getJson('/test-c2b-search?location_id='.$second.'&search=1800')->assertForbidden();
    }

    public function test_c2b_registration_uses_saved_branch_number_and_authenticated_callback_urls(): void
    {
        [$business, $user, $first] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        DB::table('business_locations')->where('id', $first)->update([
            'pos_mpesa_store_number' => '5426000', 'pos_c2b_till_number' => '5426425',
            'pos_c2b_paybill_number' => '600123', 'pos_c2b_paybill_shared' => true,
        ]);
        config(['mpesa.consumer_key' => 'c2b-key', 'mpesa.consumer_secret' => 'c2b-secret', 'mpesa.shortcode_type' => 'till']);
        \Illuminate\Support\Facades\URL::forceScheme('https');
        Route::middleware('web')->post('/test-c2b-register/{location}', [\App\Http\Controllers\PosMpesaC2bController::class, 'register']);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'test-token']),
            'https://api.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::sequence()
                ->push(['ResponseCode' => '0'])
                ->push(['ResponseCode' => '00000000', 'ResponseDescription' => 'Success']),
        ]);
        $input = ['type' => 'till', 'number' => '5426425', 'shared' => false];
        $this->actingAs($user)->postJson('https://localhost/test-c2b-register/'.$first, $input)->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->url(), '/registerurl')
            && $request['ShortCode'] === '5426425'
            && str_starts_with($request['ConfirmationURL'], 'https://')
            && str_contains($request['ConfirmationURL'], 'signature=')
            && str_contains($request['ValidationURL'], '/validation'));
        $this->assertDatabaseHas('business_locations', ['id' => $first, 'pos_mpesa_c2b_shortcode' => '5426425']);
        config(['mpesa.shortcode_type' => 'paybill']);
        $this->postJson('https://localhost/test-c2b-register/'.$first, $input)->assertUnprocessable();
        $input = ['type' => 'paybill', 'number' => '600123', 'shared' => true];
        $this->postJson('https://localhost/test-c2b-register/'.$first, $input)->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->url(), '/registerurl')
            && $request['ShortCode'] === '600123' && $request['ResponseType'] === 'Completed'
            && ! str_contains($request['ConfirmationURL'], '/mpesa/'));
        $this->assertDatabaseHas('business_locations', [
            'id' => $first, 'pos_mpesa_c2b_shortcode' => '600123', 'pos_c2b_registered_shared' => 1,
        ]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'test-token']),
            'https://api.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::response([
                'errorCode' => '400.002.02', 'requestId' => 'request-123',
                'errorMessage' => 'Bad Request - Invalid ValidationURL - URL has the word MPESA: https://example.test/?signature=secret',
            ], 400),
        ]);
        \Illuminate\Support\Facades\Log::shouldReceive('warning')->once()->with(
            'Safaricom C2B registration request failed.',
            [
                'location_id' => $first, 'exception' => \Illuminate\Http\Client\RequestException::class,
                'status' => 400, 'safaricom_error_code' => '400.002.02', 'safaricom_request_id' => 'request-123',
                'safaricom_error_message' => 'Bad Request - Invalid ValidationURL - URL has the word MPESA: [redacted URL]',
            ]
        );
        $this->postJson('https://localhost/test-c2b-register/'.$first, $input)
            ->assertUnprocessable()->assertJsonValidationErrors('c2b');
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'test-token']),
            'https://api.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::response([
                'errorCode' => 'https://example.test/callback?signature=secret',
                'requestId' => ['unexpected'],
                'errorMessage' => "Invalid ValidationURL signature=secret-token\npassword:pass-secret Bearer access-token",
            ], 400),
        ]);
        \Illuminate\Support\Facades\Log::shouldReceive('warning')->once()->with(
            'Safaricom C2B registration request failed.',
            [
                'location_id' => $first, 'exception' => \Illuminate\Http\Client\RequestException::class,
                'status' => 400,
                'safaricom_error_message' => 'Invalid ValidationURL signature=[redacted] password=[redacted] Bearer [redacted]',
            ]
        );
        $this->postJson('https://localhost/test-c2b-register/'.$first, $input)
            ->assertUnprocessable()->assertJsonValidationErrors('c2b');
        \Illuminate\Support\Facades\URL::forceScheme(null);
    }

    public function test_pos_settings_use_the_default_shortcode_type_when_no_credentials_are_saved(): void
    {
        [$business] = $this->fixture();
        foreach (['till' => 'Till', 'paybill' => 'PayBill'] as $type => $label) {
            config(['mpesa.shortcode_type' => $type]);
            $modal = view('business.partials.pos_mpesa_settings_modal', [
                'pos_mpesa_settings' => null,
                'pos_mpesa_locations' => \App\BusinessLocation::where('business_id', $business->id)->get(),
                'errors' => new \Illuminate\Support\ViewErrorBag(),
            ])->render();

            $this->assertMatchesRegularExpression('/<option[^>]*value="'.$type.'"[^>]*selected/', $modal);
            $this->assertStringContainsString('Direct payments use the default '.$label, $modal);
        }
    }

    public function test_credentials_and_branch_mappings_are_private_validated_and_business_scoped(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        [$otherBusiness, , $foreign] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        Route::middleware('web')->post('/test-pos-mpesa-settings', [\App\Http\Controllers\PosMpesaSettingsController::class, 'update']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        $this->post('http://localhost/test-pos-mpesa-settings', [
            'consumer_key' => 'partial-key', 'shortcode_type' => 'till',
        ])->assertSessionHasErrors(['consumer_secret', 'shortcode', 'passkey', 'callback_url'], null, 'posMpesa');
        $this->assertNull(session('_old_input.consumer_key'));
        $this->assertDatabaseMissing('business_pos_mpesa_settings', ['business_id' => $business->id]);
        $data = [
            'enabled' => 1,
            'consumer_key' => 'pos-key', 'consumer_secret' => 'pos-secret', 'shortcode' => '174379',
            'shortcode_type' => 'till', 'passkey' => 'pos-passkey', 'callback_url' => 'https://pos.test/mpesa/callback',
            'store_numbers' => [$first => '5426425', $second => '5426426'],
            'c2b_paybill_numbers' => [$first => '600123', $second => '600124'],
            'c2b_till_numbers' => [$first => '5426000', $second => '5426001'],
            'c2b_shared' => [$first => 1, $second => 0],
        ];
        $this->post('http://localhost/test-pos-mpesa-settings', $data)->assertSessionHas('status.success', 1);
        $settings = BusinessPosMpesaSetting::where('business_id', $business->id)->firstOrFail();
        $this->assertSame('pos-secret', $settings->consumer_secret);
        $raw = DB::table('business_pos_mpesa_settings')->where('business_id', $business->id)->first();
        $this->assertStringNotContainsString('pos-secret', $raw->consumer_secret);
        $this->assertStringNotContainsString('pos-passkey', $raw->passkey);
        $this->assertArrayNotHasKey('consumer_secret', $settings->toArray());
        $this->assertDatabaseHas('business_locations', ['id' => $first, 'pos_mpesa_store_number' => '5426425']);
        $this->assertDatabaseHas('business_locations', [
            'id' => $first, 'pos_c2b_paybill_number' => '600123', 'pos_c2b_till_number' => '5426000',
            'pos_c2b_paybill_shared' => 1,
        ]);
        $modal = view('business.partials.pos_mpesa_settings_modal', [
            'pos_mpesa_settings' => $settings,
            'pos_mpesa_locations' => \App\BusinessLocation::where('business_id', $business->id)->get(),
        ])->render();
        $this->assertStringContainsString('5426425', $modal);
        $this->assertStringNotContainsString('pos-secret', $modal);
        $this->assertStringNotContainsString('pos-passkey', $modal);
        $data['store_numbers'] = [$first => 'not-a-number'];
        $this->post('http://localhost/test-pos-mpesa-settings', $data)->assertSessionHasErrors('store_numbers.'.$first, null, 'posMpesa');

        $data['store_numbers'] = [$foreign => '111111'];
        $this->post('http://localhost/test-pos-mpesa-settings', $data)->assertSessionHasErrors('store_numbers', null, 'posMpesa');
        $this->assertDatabaseHas('business_locations', ['id' => $foreign, 'pos_mpesa_store_number' => null]);
        $this->assertDatabaseMissing('business_pos_mpesa_settings', ['business_id' => $otherBusiness->id]);
        $data['store_numbers'] = [$first => '5426427'];
        $data['shortcode_type'] = 'paybill';
        unset($data['consumer_key'], $data['consumer_secret'], $data['passkey']);
        $this->post('http://localhost/test-pos-mpesa-settings', $data)->assertSessionHas('status.success', 1);
        $this->assertSame('pos-secret', $settings->fresh()->consumer_secret);
        $this->assertDatabaseHas('business_locations', ['id' => $first, 'pos_mpesa_store_number' => '5426427']);
        $this->assertDatabaseHas('business_locations', [
            'id' => $first, 'pos_c2b_paybill_number' => '600123', 'pos_c2b_till_number' => '5426000',
        ]);
        $tampered = $data;
        $tampered['c2b_paybill_numbers'] = [$foreign => '600999'];
        $this->post('http://localhost/test-pos-mpesa-settings', $tampered)
            ->assertSessionHasErrors('c2b', null, 'posMpesa');
        $this->assertDatabaseHas('business_locations', ['id' => $foreign, 'pos_c2b_paybill_number' => null]);

        $data['clear_credentials'] = 1;
        $this->post('http://localhost/test-pos-mpesa-settings', $data)->assertSessionHas('status.success', 1);
        $this->assertDatabaseMissing('business_pos_mpesa_settings', ['business_id' => $business->id]);
        $user->revokePermissionTo('business_settings.access');
        $this->actingAs($user->fresh())->post('http://localhost/test-pos-mpesa-settings', $data)->assertForbidden();
    }

    public function test_till_prompts_use_branch_store_and_status_uses_original_credentials(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$second));
        DB::table('business_locations')->where('id', $first)->update(['pos_mpesa_store_number' => '5426425']);
        $setting = BusinessPosMpesaSetting::create([
            'business_id' => $business->id, 'enabled' => true, 'consumer_key' => 'pos-key', 'consumer_secret' => 'pos-secret',
            'shortcode' => '174379', 'shortcode_type' => 'till', 'passkey' => 'pos-passkey',
            'callback_url' => 'https://pos.test/mpesa/callback',
        ]);
        config(['mpesa.consumer_key' => 'env-key', 'mpesa.consumer_secret' => 'env-secret', 'mpesa.shortcode' => '999999', 'mpesa.passkey' => 'env-passkey', 'mpesa.callback' => 'https://env.test/callback']);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'token']),
            'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::sequence()
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant', 'CheckoutRequestID' => 'checkout'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant-2', 'CheckoutRequestID' => 'checkout-2'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant-3', 'CheckoutRequestID' => 'checkout-mobile']),
            'https://api.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response(['ResultCode' => '4999', 'ResultDesc' => 'Pending']),
        ]);
        Route::middleware('web')->post('/test-pos-mpesa-push', [MpesaController::class, 'initiatePayment']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        $input = ['payment_type' => 'sell', 'phone' => '0712345678', 'amount' => 100, 'location_id' => $second];
        $this->postJson('http://localhost/test-pos-mpesa-push', $input)->assertStatus(422)->assertJson(['message' => __('payment.pos_mpesa_store_required')]);
        Http::assertNothingSent();
        $input['location_id'] = 999999;
        $this->postJson('http://localhost/test-pos-mpesa-push', $input)->assertStatus(422)->assertJson(['message' => __('payment.pos_mpesa_location_required')]);
        Http::assertNothingSent();
        $setting->update(['passkey' => '']);
        $input['location_id'] = $first;
        $this->postJson('http://localhost/test-pos-mpesa-push', $input)->assertStatus(503)
            ->assertJson(['message' => __('payment.pos_mpesa_incomplete')]);
        Http::assertNothingSent();
        $setting->update(['passkey' => 'pos-passkey']);
        $input['location_id'] = $first;
        $this->postJson('http://localhost/test-pos-mpesa-push', $input)->assertOk()->assertJson(['checkout_request_id' => 'checkout']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpush/v1/') &&
            $request['BusinessShortCode'] === '174379' && $request['PartyB'] === '5426425' &&
            $request['TransactionType'] === 'CustomerBuyGoodsOnline' && $request['CallBackURL'] === 'https://pos.test/mpesa/callback');
        $payment = MpesaPayment::where('checkout_request_id', 'checkout')->firstOrFail();
        $this->assertSame($first, (int) $payment->pos_location_id);
        $this->assertArrayNotHasKey('pos_credentials', $payment->toArray());
        $this->assertStringNotContainsString('pos-secret', DB::table('mpesa_payments')->where('id', $payment->id)->value('pos_credentials'));
        DB::table('business_locations')->where('id', $second)->update(['pos_mpesa_store_number' => '5426426']);
        $user->revokePermissionTo('location.'.$second);
        $this->actingAs($user->fresh())->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        $input['location_id'] = $second;
        $this->postJson('http://localhost/test-pos-mpesa-push', $input)->assertStatus(422)
            ->assertJson(['message' => __('payment.pos_mpesa_location_required')]);
        $user->givePermissionTo('location.'.$second);
        $this->actingAs($user->fresh())->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        $this->postJson('http://localhost/test-pos-mpesa-push', $input)->assertOk()->assertJson(['checkout_request_id' => 'checkout-2']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpush/v1/') &&
            $request['BusinessShortCode'] === '174379' && $request['PartyB'] === '5426426');
        Route::middleware('web')->post('/test-mobile-mpesa-push', [\App\Http\Controllers\Api\Mobile\MpesaController::class, 'stkPush']);
        $this->postJson('http://localhost/test-mobile-mpesa-push', $input)
            ->assertOk()->assertJsonPath('data.checkout_request_id', 'checkout-mobile');
        $this->assertDatabaseHas('mpesa_payments', ['checkout_request_id' => 'checkout-mobile', 'pos_location_id' => $second]);

        $setting->update(['consumer_key' => 'new-key', 'consumer_secret' => 'new-secret', 'shortcode' => '888888']);
        $result = app(MpesaController::class)->queryMpesaPaymentStatus('checkout');
        $this->assertSame('pending', $result['status']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpushquery/') && $request['BusinessShortCode'] === '174379');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/oauth/') &&
            $request->hasHeader('Authorization', 'Basic '.base64_encode('pos-key:pos-secret')));
    }

    public function test_successful_stk_query_waits_for_callback_receipt_and_callback_repairs_early_paid_record(): void
    {
        [$business, $user, $first] = $this->fixture();
        config([
            'mpesa.consumer_key' => 'key', 'mpesa.consumer_secret' => 'secret',
            'mpesa.shortcode' => '174379', 'mpesa.passkey' => 'passkey',
            'mpesa.callback' => 'https://pos.test/callback',
        ]);
        $payment = MpesaPayment::create([
            'business_id' => $business->id, 'user_id' => $user->id, 'pos_location_id' => $first,
            'phone_number' => '254712345678', 'amount' => 12, 'payment_type' => 'sell',
            'account_reference' => 'QUERY-RECEIPT', 'merchant_request_id' => 'merchant-query-receipt',
            'checkout_request_id' => 'checkout-query-receipt', 'transaction_status' => 'pending',
        ]);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'token']),
            'https://api.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
                'ResultCode' => '0', 'ResultDesc' => 'The service request is processed successfully.',
            ]),
        ]);

        $status = app(MpesaController::class)->queryMpesaPaymentStatus('checkout-query-receipt');
        $this->assertSame('pending', $status['status']);
        $this->assertNull($status['mpesa_receipt_number']);
        $this->assertSame('pending', $payment->fresh()->transaction_status);

        $payment->update(['transaction_status' => 'paid']);
        $callback = [
            'Body' => ['stkCallback' => [
                'MerchantRequestID' => 'merchant-query-receipt',
                'CheckoutRequestID' => 'checkout-query-receipt',
                'ResultCode' => 0,
                'ResultDesc' => 'The service request is processed successfully.',
                'CallbackMetadata' => ['Item' => [
                    ['Name' => 'Amount', 'Value' => 12],
                    ['Name' => 'PhoneNumber', 'Value' => 254712345678],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => 'QUERY12345'],
                ]],
            ]],
        ];
        $request = \Illuminate\Http\Request::create('/api/mpesa/callback', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode($callback));
        $response = app(\App\Http\Controllers\MpesaCallbackController::class)->handleCallback($request);
        $this->assertSame(200, $response->getStatusCode());

        $this->assertSame('paid', $payment->fresh()->transaction_status);
        $this->assertSame('QUERY12345', $payment->fresh()->mpesa_receipt_number);
        $this->assertEquals(12, $payment->fresh()->amount);
    }

    public function test_unconfigured_sales_use_environment_and_paybill_uses_its_shortcode(): void
    {
        [$business, $user, $first] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        config(['mpesa.store_number' => null]);
        config(['mpesa.consumer_key' => 'env-key', 'mpesa.consumer_secret' => 'env-secret', 'mpesa.shortcode' => '999999', 'mpesa.passkey' => 'env-passkey', 'mpesa.callback' => 'https://env.test/callback', 'mpesa.shortcode_type' => 'paybill']);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'token']),
            'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::sequence()
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant-1', 'CheckoutRequestID' => 'checkout-1'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant-2', 'CheckoutRequestID' => 'checkout-2'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant-3', 'CheckoutRequestID' => 'checkout-3'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant-4', 'CheckoutRequestID' => 'checkout-4']),
        ]);
        Route::middleware('web')->post('/test-pos-mpesa-fallback', [MpesaController::class, 'initiatePayment']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        $input = ['payment_type' => 'sell', 'phone' => '0712345678', 'amount' => 100, 'location_id' => $first];
        $this->postJson('http://localhost/test-pos-mpesa-fallback', $input)->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpush/v1/') &&
            $request['BusinessShortCode'] === '999999' && $request['PartyB'] === '999999');
        BusinessPosMpesaSetting::create([
            'business_id' => $business->id, 'enabled' => true, 'consumer_key' => 'pos-key', 'consumer_secret' => 'pos-secret',
            'shortcode' => '174379', 'shortcode_type' => 'paybill', 'passkey' => 'pos-passkey',
            'callback_url' => 'https://pos.test/mpesa/callback',
        ]);
        $this->postJson('http://localhost/test-pos-mpesa-fallback', $input)->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpush/v1/') &&
            $request['BusinessShortCode'] === '174379' && $request['PartyB'] === '174379' &&
            $request['TransactionType'] === 'CustomerPayBillOnline');
        $this->assertDatabaseHas('mpesa_payments', ['checkout_request_id' => 'checkout-1']);
        $this->assertDatabaseHas('mpesa_payments', ['checkout_request_id' => 'checkout-2', 'pos_location_id' => $first]);
        \App\AdminSetting::firstOrCreate([])->update([
            'subscription_mpesa_consumer_key' => 'sub-key', 'subscription_mpesa_consumer_secret' => 'sub-secret',
            'subscription_mpesa_shortcode' => '777777', 'subscription_mpesa_passkey' => 'sub-passkey',
            'subscription_mpesa_callback' => 'https://subscription.test/callback',
            'subscription_mpesa_shortcode_type' => 'paybill',
        ]);
        $input['payment_type'] = 'subscription';
        $this->postJson('http://localhost/test-pos-mpesa-fallback', $input)->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpush/v1/') &&
            $request['BusinessShortCode'] === '777777' && $request['CallBackURL'] === 'https://subscription.test/callback');

        BusinessPosMpesaSetting::where('business_id', $business->id)->delete();
        Route::middleware('web')->post('/test-pos-mpesa-after-clear', [MpesaController::class, 'initiatePayment']);
        $input['payment_type'] = 'sell';
        $this->postJson('http://localhost/test-pos-mpesa-after-clear', $input)->assertOk()->assertJson(['checkout_request_id' => 'checkout-4']);
        $this->assertDatabaseHas('mpesa_payments', ['checkout_request_id' => 'checkout-2', 'pos_location_id' => $first]);
        $this->assertDatabaseHas('mpesa_payments', ['checkout_request_id' => 'checkout-4', 'pos_location_id' => null]);
    }

    public function test_paybill_child_prompts_use_the_branch_and_parent_credentials(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        [, , $foreign] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$second));
        $this->actingAs($user)->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        Route::middleware('web')->post('/test-child-settings', [\App\Http\Controllers\PosMpesaSettingsController::class, 'update']);
        Route::middleware('web')->post('/test-child-push', [MpesaController::class, 'initiatePayment']);
        Route::middleware('web')->post('/test-child-mobile', [\App\Http\Controllers\Api\Mobile\MpesaController::class, 'stkPush']);
        $settings = [
            'enabled' => 1, 'shortcode_type' => 'paybill', 'use_child_paybills' => 1,
            'consumer_key' => 'pos-key', 'consumer_secret' => 'pos-secret',
            'shortcode' => '174379', 'passkey' => 'pos-passkey', 'callback_url' => 'https://pos.test/mpesa/callback',
            'child_paybills' => [$first => '600123', $second => ''],
        ];
        $this->post('http://localhost/test-child-settings', $settings)->assertSessionHas('status.success', 1);
        $this->assertDatabaseHas('business_locations', ['id' => $first, 'pos_mpesa_child_paybill' => '600123']);
        $this->assertTrue(BusinessPosMpesaSetting::where('business_id', $business->id)->firstOrFail()->use_child_paybills);

        $invalid = $settings;
        $invalid['child_paybills'] = [$first => 'bad'];
        $this->post('http://localhost/test-child-settings', $invalid)->assertSessionHasErrors('child_paybills.'.$first, null, 'posMpesa');
        $invalid['child_paybills'] = [$foreign => '600999'];
        $this->post('http://localhost/test-child-settings', $invalid)->assertSessionHasErrors('child_paybills', null, 'posMpesa');
        $this->assertDatabaseHas('business_locations', ['id' => $foreign, 'pos_mpesa_child_paybill' => null]);

        config(['mpesa.consumer_key' => 'env-key', 'mpesa.consumer_secret' => 'env-secret', 'mpesa.shortcode' => '999999',
            'mpesa.passkey' => 'env-passkey', 'mpesa.callback' => 'https://env.test/callback', 'mpesa.shortcode_type' => 'paybill', 'mpesa.store_number' => null]);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'token']),
            'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::sequence()
                ->push(['ResponseCode' => '0', 'CheckoutRequestID' => 'child-first'])
                ->push(['ResponseCode' => '0', 'CheckoutRequestID' => 'child-second'])
                ->push(['ResponseCode' => '0', 'CheckoutRequestID' => 'parent-only'])
                ->push(['ResponseCode' => '0', 'CheckoutRequestID' => 'env-only'])
                ->push(['ResponseCode' => '0', 'CheckoutRequestID' => 'till-store']),
            'https://api.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response(['ResultCode' => '4999', 'ResultDesc' => 'Pending']),
        ]);
        $input = ['payment_type' => 'sell', 'phone' => '0712345678', 'amount' => 100, 'location_id' => $second];
        $this->postJson('http://localhost/test-child-push', $input)->assertStatus(422)
            ->assertJson(['message' => __('payment.pos_mpesa_child_paybill_required')]);
        Http::assertNothingSent();
        $settings['child_paybills'][$second] = '600124';
        $this->post('http://localhost/test-child-settings', $settings)->assertSessionHas('status.success', 1);
        $input['location_id'] = $first;
        $this->postJson('http://localhost/test-child-push', $input)->assertOk()->assertJson(['checkout_request_id' => 'child-first']);
        $input['location_id'] = $second;
        $this->postJson('http://localhost/test-child-mobile', $input)->assertOk()->assertJsonPath('data.checkout_request_id', 'child-second');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpush/v1/') &&
            $request['BusinessShortCode'] === '174379' && $request['PartyB'] === '600123' &&
            $request['Password'] === base64_encode('174379pos-passkey'.$request['Timestamp']) &&
            $request['TransactionType'] === 'CustomerPayBillOnline');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpush/v1/') &&
            $request['BusinessShortCode'] === '174379' && $request['PartyB'] === '600124');
        $payment = MpesaPayment::where('checkout_request_id', 'child-first')->firstOrFail();
        $this->assertSame('600123', $payment->pos_credentials['store_number']);
        $this->assertSame($first, (int) $payment->pos_location_id);

        $settings['use_child_paybills'] = 0;
        $this->post('http://localhost/test-child-settings', $settings)->assertSessionHas('status.success', 1);
        $input['location_id'] = $first;
        $this->postJson('http://localhost/test-child-push', $input)->assertOk()->assertJson(['checkout_request_id' => 'parent-only']);
        $settings['enabled'] = 0;
        $settings['use_child_paybills'] = 1;
        $this->post('http://localhost/test-child-settings', $settings)->assertSessionHas('status.success', 1);
        Route::middleware('web')->post('/test-child-env-push', [MpesaController::class, 'initiatePayment']);
        $this->postJson('http://localhost/test-child-env-push', $input)->assertOk()->assertJson(['checkout_request_id' => 'env-only']);
        $settings['enabled'] = 1;
        $settings['shortcode_type'] = 'till';
        $settings['store_numbers'] = [$first => '5426425'];
        unset($settings['use_child_paybills']);
        $this->post('http://localhost/test-child-settings', $settings)->assertSessionHas('status.success', 1);
        $this->assertTrue(BusinessPosMpesaSetting::where('business_id', $business->id)->firstOrFail()->use_child_paybills);
        $this->postJson('http://localhost/test-child-push', $input)->assertOk()->assertJson(['checkout_request_id' => 'till-store']);
        $pushes = Http::recorded(fn ($request) => str_contains($request->url(), '/stkpush/v1/'))->map(fn ($pair) => $pair[0]->data())->values();
        $this->assertSame(['600123', '600124', '174379', '999999', '5426425'], $pushes->pluck('PartyB')->all());
        $this->assertSame('CustomerBuyGoodsOnline', $pushes->last()['TransactionType']);
        $this->assertSame('pending', app(MpesaController::class)->queryMpesaPaymentStatus('child-first')['status']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpushquery/') && $request['BusinessShortCode'] === '174379');
    }

    public function test_toggle_retains_credentials_and_switches_new_prompts_without_changing_pending_queries(): void
    {
        [$business, $user, $first] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        $this->actingAs($user)->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        Route::middleware('web')->post('/test-toggle-settings', [\App\Http\Controllers\PosMpesaSettingsController::class, 'update']);
        $url = 'http://localhost/test-toggle-settings';
        $this->post($url, ['enabled' => 1, 'shortcode_type' => 'till'])
            ->assertSessionHasErrors(['consumer_key', 'consumer_secret', 'shortcode', 'passkey', 'callback_url'], null, 'posMpesa');
        $data = [
            'enabled' => 1, 'consumer_key' => 'pos-key', 'consumer_secret' => 'pos-secret',
            'shortcode' => '174379', 'shortcode_type' => 'till', 'passkey' => 'pos-passkey',
            'callback_url' => 'https://pos.test/callback', 'store_numbers' => [$first => '5426425'],
        ];
        $this->post($url, $data)->assertSessionHas('status.success', 1);
        config(['mpesa.store_number' => null]);
        config(['mpesa.consumer_key' => 'env-key', 'mpesa.consumer_secret' => 'env-secret', 'mpesa.shortcode' => '999999', 'mpesa.passkey' => 'env-passkey', 'mpesa.callback' => 'https://env.test/callback', 'mpesa.shortcode_type' => 'paybill']);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'token']),
            'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::sequence()
                ->push(['ResponseCode' => '0', 'CheckoutRequestID' => 'toggle-on'])
                ->push(['ResponseCode' => '0', 'CheckoutRequestID' => 'toggle-off'])
                ->push(['ResponseCode' => '0', 'CheckoutRequestID' => 'toggle-on-again']),
            'https://api.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response(['ResultCode' => '4999', 'ResultDesc' => 'Pending']),
        ]);
        $input = ['payment_type' => 'sell', 'phone' => '0712345678', 'amount' => 100, 'location_id' => $first];
        Route::middleware('web')->post('/test-toggle-push-on', [MpesaController::class, 'initiatePayment']);
        $this->postJson('http://localhost/test-toggle-push-on', $input)->assertOk()->assertJson(['checkout_request_id' => 'toggle-on']);

        $this->post($url, ['enabled' => 0, 'shortcode_type' => 'till'])->assertSessionHas('status.success', 1);
        $setting = BusinessPosMpesaSetting::where('business_id', $business->id)->firstOrFail();
        $this->assertFalse($setting->enabled);
        $this->assertSame('pos-secret', $setting->consumer_secret);
        $this->assertDatabaseHas('business_locations', ['id' => $first, 'pos_mpesa_store_number' => '5426425']);
        Route::middleware('web')->post('/test-toggle-push-off', [MpesaController::class, 'initiatePayment']);
        $this->postJson('http://localhost/test-toggle-push-off', $input)->assertOk()->assertJson(['checkout_request_id' => 'toggle-off']);
        $this->assertSame('pending', app(MpesaController::class)->queryMpesaPaymentStatus('toggle-on')['status']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpushquery/') && $request['BusinessShortCode'] === '174379');

        $this->post($url, ['enabled' => 1, 'shortcode_type' => 'till'])->assertSessionHas('status.success', 1);
        $this->assertTrue($setting->fresh()->enabled);
        Route::middleware('web')->post('/test-toggle-push-on-again', [MpesaController::class, 'initiatePayment']);
        $this->postJson('http://localhost/test-toggle-push-on-again', $input)->assertOk()->assertJson(['checkout_request_id' => 'toggle-on-again']);
        $pushes = Http::recorded(fn ($request) => str_contains($request->url(), '/stkpush/v1/'))->map(fn ($pair) => $pair[0]->data())->values();
        $this->assertSame(['174379', '999999', '174379'], $pushes->pluck('BusinessShortCode')->all());
        $this->assertSame(['5426425', '999999', '5426425'], $pushes->pluck('PartyB')->all());
    }

    public function test_existing_configurations_remain_enabled_after_toggle_migration(): void
    {
        [$business] = $this->fixture();
        $setting = BusinessPosMpesaSetting::create([
            'business_id' => $business->id, 'consumer_key' => 'pos-key', 'consumer_secret' => 'pos-secret',
            'shortcode' => '174379', 'shortcode_type' => 'paybill', 'passkey' => 'pos-passkey',
            'callback_url' => 'https://pos.test/callback',
        ]);
        $this->assertFalse($setting->fresh()->enabled);
        $migration = require database_path('migrations/2026_12_06_000004_add_pos_mpesa_enabled.php');
        $migration->down();
        $migration->up();
        $this->assertTrue($setting->fresh()->enabled);
    }

    public function test_sales_and_subscriptions_use_default_configuration_or_report_when_it_is_missing(): void
    {
        [$business, $user, $first] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        $this->actingAs($user)->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        config([
            'mpesa.consumer_key' => null, 'mpesa.consumer_secret' => null, 'mpesa.shortcode' => null,
            'mpesa.passkey' => null, 'mpesa.callback' => null, 'mpesa.shortcode_type' => 'paybill',
        ]);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'token']),
            'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::sequence()
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'm1', 'CheckoutRequestID' => 'env-sale'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'm2', 'CheckoutRequestID' => 'env-subscription'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'm3', 'CheckoutRequestID' => 'env-subscription-direct']),
        ]);
        Route::middleware('web')->post('/test-mpesa-no-config', [MpesaController::class, 'initiatePayment']);
        $url = 'http://localhost/test-mpesa-no-config';
        $input = ['phone' => '0712345678', 'amount' => 100, 'location_id' => $first];
        foreach (['sell', 'subscription'] as $type) {
            $this->postJson($url, $input + ['payment_type' => $type])
                ->assertStatus(503)->assertJson(['message' => __('payment.mpesa_configuration_missing')]);
        }
        Route::middleware('web')->post('/test-mobile-mpesa-no-config', [\App\Http\Controllers\Api\Mobile\MpesaController::class, 'stkPush']);
        $this->postJson('http://localhost/test-mobile-mpesa-no-config', $input)
            ->assertStatus(503)->assertJson(['message' => __('payment.mpesa_configuration_missing')]);
        $direct = app(MpesaController::class);
        $direct->applySubscriptionCredentials();
        $this->assertSame(
            ['success' => false, 'errorMessage' => __('payment.mpesa_configuration_missing')],
            $direct->initiatePaymentDirect('254712345678', 100, 'SUB-REF')
        );
        Http::assertNothingSent();

        config([
            'mpesa.consumer_key' => 'env-key', 'mpesa.consumer_secret' => 'env-secret', 'mpesa.shortcode' => '999999',
            'mpesa.passkey' => 'env-passkey', 'mpesa.callback' => null,
        ]);
        Route::middleware('web')->post('/test-mpesa-no-callback', [MpesaController::class, 'initiatePayment']);
        $this->postJson('http://localhost/test-mpesa-no-callback', $input + ['payment_type' => 'sell'])
            ->assertStatus(503)->assertJson(['message' => __('payment.mpesa_configuration_missing')]);
        $direct = app(MpesaController::class);
        $direct->applySubscriptionCredentials();
        $this->assertSame(
            ['success' => false, 'errorMessage' => __('payment.mpesa_configuration_missing')],
            $direct->initiatePaymentDirect('254712345678', 100, 'SUB-REF')
        );
        Http::assertNothingSent();

        config(['mpesa.callback' => 'https://env.test/callback']);
        Route::middleware('web')->post('/test-mpesa-env-sale', [MpesaController::class, 'initiatePayment']);
        Route::middleware('web')->post('/test-mpesa-env-subscription', [MpesaController::class, 'initiatePayment']);
        $this->postJson('http://localhost/test-mpesa-env-sale', $input + ['payment_type' => 'sell'])->assertOk();
        $this->postJson('http://localhost/test-mpesa-env-subscription', $input + ['payment_type' => 'subscription'])->assertOk();
        $direct = app(MpesaController::class);
        $direct->applySubscriptionCredentials();
        $this->assertTrue($direct->initiatePaymentDirect('254712345678', 100, 'SUB-REF')['success']);
        $pushes = Http::recorded(fn ($request) => str_contains($request->url(), '/stkpush/v1/'))->map(fn ($pair) => $pair[0]->data());
        $this->assertCount(3, $pushes);
        $this->assertSame(['999999', '999999', '999999'], $pushes->pluck('BusinessShortCode')->all());
        $this->assertSame(['https://env.test/callback', 'https://env.test/callback', 'https://env.test/callback'], $pushes->pluck('CallBackURL')->all());
    }
}
