<?php

namespace Tests\Feature;

use App\Business;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PosOptionalPaymentFieldsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->user = User::factory()->create();
        $currencyId = DB::table('currencies')->insertGetId([
            'country' => 'Kenya', 'currency' => 'Kenyan Shilling', 'code' => 'KES',
            'symbol' => 'KSh', 'thousand_separator' => ',', 'decimal_separator' => '.',
        ]);
        $business = Business::create([
            'name' => 'Checkout Visibility Test', 'currency_id' => $currencyId, 'owner_id' => $this->user->id,
            'tax_number_1' => 'P000000000A', 'tax_label_1' => 'PIN',
            'stop_selling_before' => 0, 'weighing_scale_setting' => '{}',
        ]);
        $this->user->update(['business_id' => $business->id]);
        $this->actingAs($this->user)->withSession([
            'user.business_id' => $business->id,
            'business.pos_settings' => json_encode(['enable_cash_denomination_on' => 'disabled']),
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ]);
    }

    public static function paymentMethods(): array
    {
        return array_map(fn ($method) => [$method], ['cash', 'mpesa', 'card', 'bank_transfer', 'cheque', 'custom_pay_1']);
    }

    /** @dataProvider paymentMethods */
    public function test_optional_controls_are_hidden_by_default_for_every_payment_mode_without_losing_values(string $method): void
    {
        $data = $this->viewData($method);
        $html = view('sale_pos.partials.payment_modal', $data)->render();
        foreach (['account_0', 'note_0', 'change_return_method', 'change_return_account', 'sale_note', 'staff_note'] as $id) {
            $this->assertControlVisibility($html, $id, false);
        }
        $xpath = $this->xpath($html);
        $this->assertSame('7', $xpath->evaluate('string(//select[@id="account_0"]/option[@selected]/@value)'));
        $this->assertSame('7', $xpath->evaluate('string(//select[@id="change_return_account"]/option[@selected]/@value)'));
        $this->assertSame('Saved payment note', $xpath->evaluate('string(//textarea[@id="note_0"])'));
        $this->assertSame('Saved sale note', $xpath->evaluate('string(//textarea[@name="sale_note"])'));
        $this->assertSame('Saved staff note', $xpath->evaluate('string(//textarea[@name="staff_note"])'));
        $this->assertSame(1, $xpath->query('//input[@id="amount_0" and not(@disabled)]')->length);
        $this->assertSame(1, $xpath->query('//select[@id="method_0" and not(@disabled)]')->length);

        $row = view('sale_pos.partials.payment_row', $data + [
            'row_index' => 2, 'payment_line' => $data['payment_lines'][0], 'removable' => true,
        ])->render();
        $this->assertControlVisibility($row, 'account_2', false);
        $this->assertControlVisibility($row, 'note_2', false);
    }

    public function test_admin_requires_an_explicit_role_grant_and_revocation_hides_the_fields_again(): void
    {
        $permission = Permission::findByName('pos.view_optional_payment_fields', 'web');
        $this->assertSame(0, DB::table('role_has_permissions')->where('permission_id', $permission->id)->count());
        $role = Role::create(['name' => 'Admin#'.$this->user->business_id, 'business_id' => $this->user->business_id]);
        $this->user->assignRole($role);
        foreach ([false, true, false] as $granted) {
            $role->syncPermissions($granted ? [$permission] : []);
            $this->user->unsetRelation('roles')->unsetRelation('permissions');
            $html = view('sale_pos.partials.payment_modal', $this->viewData('cash'))->render();
            foreach (['account_0', 'note_0', 'change_return_method', 'change_return_account', 'sale_note', 'staff_note'] as $id) {
                $this->assertControlVisibility($html, $id, $granted);
            }
        }
    }

    public function test_shared_payment_forms_outside_pos_keep_their_optional_fields(): void
    {
        $data = $this->viewData('cash');
        $html = view('sale_pos.partials.payment_row_form', $data + [
            'row_index' => 0, 'payment_line' => $data['payment_lines'][0],
        ])->render();
        $this->assertControlVisibility($html, 'account_0', true);
        $this->assertControlVisibility($html, 'note_0', true);
    }

    private function viewData(string $method): array
    {
        $line = [
            'method' => $method, 'amount' => 30, 'note' => 'Saved payment note', 'account_id' => 7,
            'card_transaction_number' => '', 'card_number' => '', 'card_type' => '', 'card_holder_name' => '',
            'card_month' => '', 'card_year' => '', 'card_security' => '', 'cheque_number' => '',
            'bank_account_number' => '', 'is_return' => 0, 'transaction_no' => '',
        ];

        return [
            'payment_lines' => [$line], 'accounts' => ['' => 'None', 7 => 'Cash account', 8 => 'Bank account'],
            'payment_types' => ['cash' => 'Cash', 'mpesa' => 'M-Pesa', 'card' => 'Card', 'bank_transfer' => 'Bank', 'cheque' => 'Cheque', 'custom_pay_1' => 'Other'],
            'change_return' => array_replace($line, ['amount' => 5, 'method' => 'cash', 'is_return' => 1]),
            'transaction' => (object) ['additional_notes' => 'Saved sale note', 'staff_note' => 'Saved staff note'],
        ];
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new \DOMXPath($document);
    }

    private function assertControlVisibility(string $html, string $id, bool $visible): void
    {
        $xpath = $this->xpath($html);
        $control = $xpath->query('//*[@id="'.$id.'"]')->item(0);
        $this->assertNotNull($control, $id.' must remain available for default mappings and submission.');
        $wrapper = $xpath->query('ancestor::*[@data-pos-optional-payment-fields][1]', $control)->item(0);
        $this->assertNotNull($wrapper, $id);
        $this->assertSame(! $visible, $wrapper->hasAttribute('hidden'), $id);
    }
}
