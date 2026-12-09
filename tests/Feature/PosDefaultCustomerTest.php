<?php

namespace Tests\Feature;

use App\Business;
use App\Contact;
use App\BusinessLocation;
use App\Http\Controllers\ContactController;
use App\InvoiceLayout;
use App\InvoiceScheme;
use App\Utils\ContactUtil;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PosDefaultCustomerTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Contact $walkIn;
    private Contact $customer;
    private User $user;
    private BusinessLocation $locationA;
    private BusinessLocation $locationB;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        $this->user = User::factory()->create();
        $currency = DB::table('currencies')->insertGetId([
            'country' => 'Kenya', 'currency' => 'Kenyan Shilling', 'code' => 'KES',
            'symbol' => 'KSh', 'thousand_separator' => ',', 'decimal_separator' => '.',
        ]);
        $this->business = Business::create([
            'name' => 'POS default test', 'currency_id' => $currency, 'owner_id' => $this->user->id,
            'tax_number_1' => 'P000000000A', 'tax_label_1' => 'PIN',
            'stop_selling_before' => 0, 'weighing_scale_setting' => '{}',
        ]);
        $this->user->update(['business_id' => $this->business->id]);
        foreach (['customer.update', 'access_all_locations'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $this->walkIn = $this->customer('Walk-In', ['is_default' => 1, 'contact_id' => 'CO0001']);
        $this->customer = $this->customer('Customer A');
        $layout = InvoiceLayout::create(['name' => 'Default', 'business_id' => $this->business->id]);
        $scheme = InvoiceScheme::create([
            'name' => 'Default', 'business_id' => $this->business->id, 'scheme_type' => 'blank',
            'start_number' => 1, 'invoice_count' => 0, 'total_digits' => 4,
        ]);
        foreach (['locationA' => 'Branch A', 'locationB' => 'Branch B'] as $field => $name) {
            $this->{$field} = BusinessLocation::create([
                'name' => $name, 'business_id' => $this->business->id, 'country' => 'Kenya',
                'state' => 'Nairobi', 'city' => 'Nairobi', 'zip_code' => '00100',
                'invoice_scheme_id' => $scheme->id, 'invoice_layout_id' => $layout->id,
            ]);
        }
        Route::middleware(['web', 'auth'])->post('/test-pos-default/{id}', [ContactController::class, 'setPosDefault']);
        Route::middleware(['web', 'auth'])->post('/test-pos-default-locations/{id}', [ContactController::class, 'setPosDefaultLocations']);
        $this->actingAs($this->user)->withSession(['user.business_id' => $this->business->id]);
    }

    public function test_toggle_is_off_initially_then_changes_only_the_business_pos_default(): void
    {
        $util = app(ContactUtil::class);
        $this->assertSame($this->walkIn->id, $util->getPosDefaultCustomer($this->business)['id']);
        $this->assertSame($this->walkIn->id, $util->getWalkInCustomer($this->business->id)['id']);
        $this->assertStringContainsString('aria-checked="false"', $this->card($this->customer));

        $this->toggle($this->customer, true)->assertRedirect()->assertSessionHas('status.success', true);
        $this->assertSame($this->customer->id, $util->getPosDefaultCustomer($this->business->fresh())['id']);
        $this->assertSame($this->walkIn->id, $util->getWalkInCustomer($this->business->id)['id']);
        $this->assertStringContainsString('aria-checked="true"', $this->card($this->customer));

        $other = $this->customer('Customer B');
        $this->toggle($other, true)->assertSessionHas('status.success', true);
        $this->assertSame($other->id, $util->getPosDefaultCustomer($this->business->fresh())['id']);
        $this->toggle($this->customer, false)->assertSessionHas('status.success', false);
        $this->assertSame($other->id, $util->getPosDefaultCustomer($this->business->fresh())['id']);
        $this->toggle($other, false)->assertSessionHas('status.success', true);
        $this->assertNull($util->getPosDefaultCustomer($this->business->fresh()));
        $this->assertSame($this->walkIn->id, $util->getWalkInCustomer($this->business->id)['id']);
    }

    public function test_rejects_unauthorized_inactive_supplier_and_other_business_customers(): void
    {
        $this->customer->update(['contact_status' => 'inactive']);
        $this->toggle($this->customer, true)->assertSessionHas('status.success', false);
        $supplier = $this->customer('Supplier', ['type' => 'supplier']);
        $this->toggle($supplier, true)->assertNotFound();
        $otherBusiness = $this->business->replicate();
        $otherBusiness->save();
        $foreign = $this->customer('Foreign', ['business_id' => $otherBusiness->id]);
        $this->toggle($foreign, true)->assertNotFound();
        $this->user->revokePermissionTo('customer.update');
        $this->toggle($this->customer, true)->assertForbidden();
        $this->assertFalse((bool) $this->business->fresh()->pos_default_customer_configured);
    }

    public function test_unavailable_customer_is_not_preselected(): void
    {
        $this->toggle($this->customer, true)->assertSessionHas('status.success', true);
        $this->customer->update(['contact_status' => 'inactive']);
        $this->assertNull(app(ContactUtil::class)->getPosDefaultCustomer($this->business->fresh()));
        $this->customer->update(['contact_status' => 'active']);
        $this->customer->delete();
        $this->assertNull(app(ContactUtil::class)->getPosDefaultCustomer($this->business->fresh()));
        $this->assertSame($this->customer->id, (int) $this->business->fresh()->pos_default_customer_id);
    }

    public function test_location_overrides_can_be_shared_replaced_and_removed_to_restore_the_business_default(): void
    {
        $util = app(ContactUtil::class);
        $locations = [$this->locationA->id, $this->locationB->id];
        $this->toggle($this->customer, true)->assertSessionHas('status.success', true);
        $other = $this->customer('Customer B', ['bc_location_code' => 'BRANCH-B']);
        $this->assignLocations($other, $locations)->assertSessionHas('status.success', true);
        $html = view('contact.partials.contact_info_tab', [
            'contact' => $other, 'pos_default_customer_id' => $this->customer->id,
            'pos_default_locations' => collect([$this->locationA->id => 'Branch A', $this->locationB->id => 'Branch B']),
            'pos_default_location_ids' => $locations,
        ])->render();
        $doc = new \DOMDocument;
        @$doc->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($doc);
        $this->assertSame(2, $xpath->query('//select[@name="locations[]" and @multiple]/option[@selected]')->length);
        $defaults = $util->getPosLocationDefaults($this->business->fresh(), $locations);
        $this->assertSame($other->id, $defaults[$this->locationA->id]['customer']['id']);
        $this->assertSame($other->id, $defaults[$this->locationB->id]['customer']['id']);
        $this->assertSame('BRANCH-B', $defaults[$this->locationB->id]['customer']['bc_location_code']);

        $this->assignLocations($other, [$this->locationA->id])->assertSessionHas('status.success', true);
        $defaults = $util->getPosLocationDefaults($this->business->fresh(), $locations);
        $this->assertSame($other->id, $defaults[$this->locationA->id]['customer']['id']);
        $this->assertSame($this->customer->id, $defaults[$this->locationB->id]['customer']['id']);
        $this->assignLocations($this->customer, [$this->locationA->id])->assertSessionHas('status.success', true);
        $this->assignLocations($other, [])->assertSessionHas('status.success', true);
        $this->assertSame($this->customer->id, $util->getPosLocationDefaults($this->business->fresh(), $locations)[$this->locationA->id]['customer']['id']);

        $this->customer->update(['contact_status' => 'inactive']);
        $defaults = $util->getPosLocationDefaults($this->business->fresh(), $locations);
        $this->assertNull($defaults[$this->locationA->id]['customer']);
        $this->assertTrue($defaults[$this->locationA->id]['unavailable']);
        $this->assertNull($defaults[$this->locationB->id]['customer']);
        $this->assertTrue($defaults[$this->locationB->id]['unavailable']);
        $this->assignLocations($this->customer, [])->assertSessionHas('status.success', true);
        $this->toggle($this->customer, false)->assertSessionHas('status.success', true);
        $defaults = $util->getPosLocationDefaults($this->business->fresh(), $locations);
        $this->assertNull($defaults[$this->locationA->id]['customer']);
        $this->assertFalse($defaults[$this->locationA->id]['unavailable']);
    }

    public function test_location_assignments_reject_unpermitted_inactive_or_foreign_locations(): void
    {
        $this->locationB->update(['is_active' => 0]);
        $this->assignLocations($this->customer, [$this->locationB->id])->assertSessionHasErrors('locations');
        $otherBusiness = $this->business->replicate();
        $otherBusiness->save();
        $foreign = $this->locationA->replicate();
        $foreign->business_id = $otherBusiness->id;
        $foreign->save();
        $this->assignLocations($this->customer, [$foreign->id])->assertSessionHasErrors('locations');
        $this->user->revokePermissionTo('access_all_locations');
        $this->user->update(['location_access_restricted' => true]);
        $this->assignLocations($this->customer, [$this->locationA->id])->assertSessionHasErrors('locations');
        $this->assertDatabaseCount('pos_location_customer_defaults', 0);
    }

    private function customer(string $name, array $attributes = []): Contact
    {
        return Contact::create(array_replace([
            'business_id' => $this->business->id, 'type' => 'customer', 'name' => $name,
            'mobile' => '-', 'contact_status' => 'active', 'created_by' => $this->user->id,
        ], $attributes));
    }

    private function toggle(Contact $contact, bool $enabled)
    {
        return $this->from('http://localhost/customer')->post('http://localhost/test-pos-default/'.$contact->id, ['enabled' => (int) $enabled]);
    }

    private function assignLocations(Contact $contact, array $locations)
    {
        return $this->from('http://localhost/customer')->post('http://localhost/test-pos-default-locations/'.$contact->id, ['locations' => $locations]);
    }

    private function card(Contact $contact): string
    {
        return view('contact.partials.contact_info_tab', [
            'contact' => $contact, 'pos_default_customer_id' => $this->business->fresh()->pos_default_customer_id,
        ])->render();
    }
}
