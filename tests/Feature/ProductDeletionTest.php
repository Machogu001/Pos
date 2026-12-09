<?php

namespace Tests\Feature;

use App\Business;
use App\Events\ProductsCreatedOrModified;
use App\Http\Controllers\ProductController;
use App\Product;
use App\System;
use App\Unit;
use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ProductDeletionTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([ProductsCreatedOrModified::class]);
        $user = User::factory()->create();
        $currencyId = DB::table('currencies')->insertGetId([
            'country' => 'Kenya', 'currency' => 'Kenyan Shilling', 'code' => 'KES',
            'symbol' => 'KSh', 'thousand_separator' => ',', 'decimal_separator' => '.',
        ]);
        $business = Business::create([
            'name' => 'Product Deletion Test', 'currency_id' => $currencyId, 'owner_id' => $user->id,
            'tax_number_1' => 'P000000000A', 'tax_label_1' => 'PIN',
            'stop_selling_before' => 0, 'weighing_scale_setting' => '{}',
        ]);
        $user->update(['business_id' => $business->id]);
        $user->givePermissionTo(Permission::findOrCreate('product.delete'));
        $unit = Unit::create([
            'business_id' => $business->id, 'actual_name' => 'Piece', 'short_name' => 'pc',
            'allow_decimal' => false, 'created_by' => $user->id,
        ]);
        $this->product = Product::create([
            'business_id' => $business->id, 'name' => 'Unused Product', 'type' => 'single',
            'unit_id' => $unit->id, 'tax_type' => 'exclusive', 'sku' => 'DELETE-1',
            'barcode_type' => 'C128', 'enable_stock' => true, 'created_by' => $user->id,
        ]);
        $productVariation = $this->product->product_variations()->create(['name' => 'DUMMY']);
        $this->product->variations()->create([
            'name' => 'DUMMY', 'product_variation_id' => $productVariation->id, 'sub_sku' => 'DELETE-1',
        ]);
        System::updateOrCreate(['key' => 'manufacturing_version'], ['value' => '1.0']);

        Route::middleware(['web', 'auth'])->group(function () {
            Route::delete('/test-delete-product/{id}', [ProductController::class, 'destroy']);
            Route::post('/test-mass-delete-products', [ProductController::class, 'massDestroy']);
        });
        $this->actingAs($user)->withSession(['user.business_id' => $business->id])
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
    }

    public static function deletionCases(): array
    {
        return [
            'single without Manufacturing tables' => [false, false, false],
            'bulk without Manufacturing tables' => [true, false, false],
            'single with unrelated recipe' => [false, true, false],
            'bulk with unrelated recipe' => [true, true, false],
            'single with ingredient reference' => [false, true, true],
            'bulk with ingredient reference' => [true, true, true],
        ];
    }

    /** @dataProvider deletionCases */
    public function test_deletion_checks_stored_ingredients_without_the_optional_module(
        bool $bulk, bool $hasTable, bool $isIngredient
    ): void {
        if ($hasTable) {
            Schema::create('mfg_recipe_ingredients', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('variation_id');
            });
            DB::table('mfg_recipe_ingredients')->insert([
                'variation_id' => $this->product->variations()->firstOrFail()->id + ($isIngredient ? 0 : 1),
            ]);
        }

        $transactionLevel = DB::transactionLevel();
        if ($bulk) {
            $this->from('http://localhost/products')->post('http://localhost/test-mass-delete-products', [
                'selected_rows' => (string) $this->product->id,
            ])->assertRedirect('http://localhost/products')->assertSessionHas('status.success', $isIngredient ? 0 : 1);
        } else {
            $response = $this->deleteJson('http://localhost/test-delete-product/'.$this->product->id)
                ->assertOk()->assertJsonPath('success', ! $isIngredient);
            if ($isIngredient) {
                $response->assertJsonPath('msg', __('lang_v1.product_used_as_manufacturing_ingredient'));
            }
        }
        $this->assertSame($transactionLevel, DB::transactionLevel());
        $this->assertSame(! $isIngredient, $this->product->fresh()->trashed());
        if ($isIngredient) {
            Event::assertNotDispatched(ProductsCreatedOrModified::class);
        } else {
            Event::assertDispatched(ProductsCreatedOrModified::class);
        }
    }
}
