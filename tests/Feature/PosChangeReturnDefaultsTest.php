<?php

namespace Tests\Feature;

use App\Account;
use App\Business;
use App\BusinessLocation;
use App\Http\Controllers\BusinessController;
use App\Http\Controllers\SellPosController;
use App\InvoiceLayout;
use App\InvoiceScheme;
use App\Transaction;
use App\TransactionPayment;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PosChangeReturnDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private BusinessLocation $location;
    private Account $cash;
    private Account $payment;
    private Account $change;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $currencyId = DB::table('currencies')->insertGetId([
            'country' => 'Kenya', 'currency' => 'Kenyan Shilling', 'code' => 'KES',
            'symbol' => 'KSh', 'thousand_separator' => ',', 'decimal_separator' => '.',
        ]);
        $this->business = Business::create([
            'name' => 'Change Defaults Test', 'currency_id' => $currencyId, 'owner_id' => $user->id,
            'tax_number_1' => 'P000000000A', 'tax_label_1' => 'PIN',
            'stop_selling_before' => 0, 'weighing_scale_setting' => '{}',
        ]);
        $user->update(['business_id' => $this->business->id]);
        foreach (['business_settings.access', 'access_all_locations'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission));
        }
        foreach (['cash', 'payment', 'change'] as $name) {
            $this->{$name} = Account::create([
                'name' => $name, 'business_id' => $this->business->id,
                'account_number' => $name, 'created_by' => $user->id,
            ]);
        }
        $layout = InvoiceLayout::create(['name' => 'Default', 'business_id' => $this->business->id]);
        $scheme = InvoiceScheme::create([
            'name' => 'Default', 'business_id' => $this->business->id,
            'scheme_type' => 'blank', 'start_number' => 1, 'invoice_count' => 0, 'total_digits' => 4,
        ]);
        $this->location = BusinessLocation::create([
            'name' => 'Main', 'business_id' => $this->business->id, 'country' => 'Kenya',
            'state' => 'Nairobi', 'city' => 'Nairobi', 'zip_code' => '00100',
            'invoice_scheme_id' => $scheme->id, 'invoice_layout_id' => $layout->id,
            'default_payment_accounts' => json_encode(['cash' => ['is_enabled' => 1, 'account' => $this->cash->id]]),
        ]);
        Route::middleware(['web', 'auth'])->post('/test-change-defaults', [BusinessController::class, 'postBusinessSettings']);
        $this->actingAs($user)->withSession([
            'user.business_id' => $this->business->id, 'user.id' => $user->id,
            'business.pos_settings' => json_encode(['enable_cash_denomination_on' => 'disabled']),
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ]);
    }

    public function test_unconfigured_change_uses_cash_then_enabled_location_account_then_payment_mapping(): void
    {
        $this->assertSame(['method' => 'cash', 'account_id' => $this->cash->id],
            TransactionPayment::resolveChangeReturnDefaults($this->business->id, $this->location));
        $this->business->update(['common_settings' => ['default_account_mappings' => ['payment' => $this->payment->id]]]);
        $this->location->update(['default_payment_accounts' => json_encode(['cash' => ['is_enabled' => 0, 'account' => $this->cash->id]])]);
        $this->assertSame($this->payment->id,
            TransactionPayment::resolveChangeReturnDefaults($this->business->id, $this->location)['account_id']);
    }

    public function test_change_mapping_wins_but_manual_selections_and_notes_are_preserved(): void
    {
        $this->business->update(['common_settings' => [
            'change_return_method' => 'card',
            'default_account_mappings' => ['change_return' => $this->change->id, 'payment' => $this->payment->id],
        ]]);
        $this->assertSame(['method' => 'card', 'account_id' => $this->change->id],
            TransactionPayment::resolveChangeReturnDefaults($this->business->id, $this->location));
        $selection = ['method' => 'cash', 'account_id' => $this->cash->id, 'note' => 'Keep note', 'payment_id' => 12];
        $this->assertSame($selection,
            TransactionPayment::resolveChangeReturnDefaults($this->business->id, $this->location, $selection));

        $input = ['payment' => [['method' => 'cash', 'amount' => 30, 'cash_tendered' => 30]]];
        $prepare = new \ReflectionMethod(SellPosController::class, 'prepareChangeReturn');
        $prepare->setAccessible(true);
        $result = $prepare->invokeArgs(app(SellPosController::class), [&$input, $this->business->id, $this->location->id]);
        $this->assertSame('cash', $result['method']);
        $this->assertSame($this->change->id, $result['account_id']);
    }

    public function test_saved_return_lines_use_change_mapping_without_changing_normal_receipt_defaults(): void
    {
        $this->business->update(['common_settings' => ['default_account_mappings' => ['change_return' => $this->change->id]]]);
        $transaction = Transaction::create([
            'business_id' => $this->business->id, 'location_id' => $this->location->id,
            'type' => 'sell', 'status' => 'final', 'payment_status' => 'paid', 'transaction_date' => now(),
            'total_before_tax' => 25, 'final_total' => 25, 'created_by' => $this->business->owner_id,
        ]);
        $data = ['business_id' => $this->business->id, 'method' => 'cash', 'amount' => 5, 'paid_on' => now(), 'created_by' => $this->business->owner_id];
        $receipt = $transaction->payment_lines()->create($data);
        $return = $transaction->payment_lines()->create($data + ['is_return' => 1]);
        $this->assertSame($this->cash->id, (int) $receipt->fresh()->account_id);
        $this->assertSame($this->change->id, (int) $return->fresh()->account_id);
        $return->update(['account_id' => null]);
        $this->assertSame($this->change->id, (int) $return->fresh()->account_id);

        $this->business->update(['common_settings' => ['default_account_mappings' => ['sell' => $this->change->id]]]);
        $this->location->update(['default_payment_accounts' => '{}']);
        $unmappedReturn = $transaction->payment_lines()->create($data + ['is_return' => 1]);
        $this->assertNull($unmappedReturn->fresh()->account_id, 'Change must not fall back to a sales/revenue account.');
    }

    public function test_business_settings_save_and_display_defaults_with_a_help_button_for_each_mapping(): void
    {
        $this->from('http://localhost/business-settings')->post('http://localhost/test-change-defaults', [
            'on_product_expiry' => 'stop_selling', 'stop_selling_before' => 0, 'fy_start_month' => 1,
            'custom_labels' => [], 'pos_settings' => [],
            'common_settings' => [
                'change_return_method' => 'card',
                'default_account_mappings' => ['change_return' => $this->change->id, 'payment' => $this->payment->id],
            ],
        ])->assertRedirect();
        $this->assertSame(1, session('status.success'), json_encode(session('status')));
        $settings = $this->business->fresh()->common_settings;
        $this->assertSame('card', $settings['change_return_method']);
        $this->assertEquals($this->change->id, $settings['default_account_mappings']['change_return']);
        $html = view('business.partials.settings_system', [
            'business' => $this->business->fresh(), 'common_settings' => $settings, 'theme_colors' => [],
            'payment_types' => ['cash' => 'Cash', 'card' => 'Card'],
        ])->render();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($document);
        $this->assertSame('card', $xpath->evaluate('string(//select[@id="default_change_return_method"]/option[@selected]/@value)'));
        $this->assertSame((string) $this->change->id,
            $xpath->evaluate('string(//select[@id="default_account_change_return"]/option[@selected]/@value)'));
        $fields = $xpath->query('//select[contains(@name, "default_account_mappings") or @id="default_change_return_method"]');
        foreach ($fields as $field) {
            $help = $xpath->query('../button[@type="button" and @data-toggle="tooltip"]', $field)->item(0);
            $this->assertNotNull($help, $field->getAttribute('name'));
            $this->assertNotEmpty($help->getAttribute('title'));
            $this->assertSame('hover focus', $help->getAttribute('data-trigger'));
        }
    }

    public function test_pos_quotation_setting_is_saved_and_controls_the_pos_button(): void
    {
        $defaults = app(\App\Utils\BusinessUtil::class)->defaultPosSettings();
        $legacySettings = $defaults;
        unset($legacySettings['disable_quotation']);
        $template = strstr(file_get_contents(resource_path('views/sale_pos/partials/pos_form_actions.blade.php')), '<script>', true);

        foreach ([
            [$legacySettings, false],
            [array_merge($defaults, ['disable_quotation' => 1]), true],
            [array_merge($defaults, ['disable_quotation' => 0]), false],
        ] as [$settings, $disabled]) {
            $settingsHtml = view('business.partials.settings_pos', [
                'pos_settings' => $settings, 'shortcuts' => [],
            ])->render();
            $settingsDocument = new \DOMDocument;
            @$settingsDocument->loadHTML('<?xml encoding="UTF-8">'.$settingsHtml);
            $settingsXPath = new \DOMXPath($settingsDocument);
            $checkbox = $settingsXPath->query('//input[@type="checkbox" and @name="pos_settings[disable_quotation]"]')->item(0);
            $this->assertNotNull($checkbox);
            $this->assertSame($disabled, $checkbox->hasAttribute('checked'));

            $html = \Illuminate\Support\Facades\Blade::render($template, [
                'pos_settings' => $settings, 'payment_types' => ['cash' => 'Cash'],
            ], true);
            $document = new \DOMDocument;
            @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
            $xpath = new \DOMXPath($document);
            $button = $xpath->query('//button[@id="pos-quotation"]')->item(0);
            $this->assertNotNull($button);
            $this->assertSame($disabled, in_array('hide', preg_split('/\s+/', trim($button->getAttribute('class')))));
        }

        foreach ([['disable_quotation' => 1], []] as $submittedSettings) {
            $this->from('http://localhost/business-settings')->post('http://localhost/test-change-defaults', [
                'on_product_expiry' => 'stop_selling', 'stop_selling_before' => 0, 'fy_start_month' => 1,
                'custom_labels' => [], 'pos_settings' => $submittedSettings,
            ])->assertRedirect();
            $this->assertSame(1, session('status.success'), json_encode(session('status')));
            $saved = json_decode($this->business->fresh()->pos_settings, true);
            $this->assertSame($submittedSettings['disable_quotation'] ?? 0, $saved['disable_quotation']);
        }

        auth()->user()->givePermissionTo(Permission::findOrCreate('disable_quotation'));
        $html = \Illuminate\Support\Facades\Blade::render($template, [
            'pos_settings' => $defaults, 'payment_types' => ['cash' => 'Cash'],
        ], true);
        $this->assertStringNotContainsString('id="pos-quotation"', $html);
    }

    public function test_invalid_methods_and_closed_deleted_or_other_business_accounts_are_rejected(): void
    {
        foreach (['advance', 'invalid-method'] as $method) {
            $this->postJson('http://localhost/test-change-defaults', ['common_settings' => ['change_return_method' => $method]])
                ->assertUnprocessable()->assertJsonValidationErrors('common_settings.change_return_method');
        }
        foreach (['closed', 'deleted', 'other-business'] as $state) {
            $this->change->refresh();
            if ($state === 'closed') {
                $this->change->update(['is_closed' => 1]);
            } elseif ($state === 'deleted') {
                $this->change->update(['is_closed' => 0]);
                $this->change->delete();
            } else {
                $this->change->restore();
                $otherBusiness = $this->business->replicate();
                $otherBusiness->save();
                $this->change->update(['business_id' => $otherBusiness->id]);
            }
            $this->postJson('http://localhost/test-change-defaults', [
                'common_settings' => ['default_account_mappings' => ['change_return' => $this->change->id]],
            ])->assertUnprocessable()->assertJsonValidationErrors('common_settings.default_account_mappings.change_return');
        }
        $this->business->update(['common_settings' => ['default_account_mappings' => ['change_return' => $this->change->id]]]);
        $this->expectException(ValidationException::class);
        TransactionPayment::resolveChangeReturnDefaults($this->business->id, $this->location);
    }
}
