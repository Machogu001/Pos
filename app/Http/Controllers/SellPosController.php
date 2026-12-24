<?php
/* LICENSE: This source file belongs to The Web Fosters. The customer
 * is provided a licence to use it.
 * Permission is hereby granted, to any person obtaining the licence of this
 * software and associated documentation files (the "Software"), to use the
 * Software for personal or business purpose ONLY. The Software cannot be
 * copied, published, distribute, sublicense, and/or sell copies of the
 * Software, and to permit persons to whom the Software is furnished to do so,
 * subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. THE AUTHOR CAN FIX
 * ISSUES ON INTIMATION. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS
 * BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION
 * OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH
 * THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
 *
 * @author     The Web Fosters <thewebfosters@gmail.com>
 * @owner      The Web Fosters <thewebfosters@gmail.com>
 * @copyright  2018 The Web Fosters
 * @license    As attached in zip file.
 */

namespace App\Http\Controllers;

use App\Account;
use App\Brands;
use App\Business;
use App\BusinessCentralMapping;
use App\BusinessLocation;
use App\Category;
use App\Contact;
use App\CustomerGroup;
use App\InvoiceLayout;
use App\InvoiceScheme;
use App\Media;
use App\Product;
use App\SellingPriceGroup;
use App\TaxRate;
use App\Transaction;
use App\TransactionPayment;
use App\TransactionSellLine;
use App\TypesOfService;
use App\User;
use App\Utils\BusinessUtil;
use App\Utils\CashRegisterUtil;
use App\Utils\ContactUtil;
use App\Utils\ModuleUtil;
use App\Utils\NotificationUtil;
use App\Utils\ProductUtil;
use App\Utils\TransactionUtil;
use App\Variation;
use App\Warranty;
use App\Services\SellPostingAuditService;
use App\AdminSetting;
use App\Services\BusinessCentralClient;
use App\Services\BusinessCentralCashSaleRecovery;
use App\Services\BusinessCentralCheckoutQuoteService;
use App\Services\BusinessCentralSaleSubmission;
use App\Services\BusinessCentralSyncService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Razorpay\Api\Api;
use Stripe\Charge;
use Stripe\Stripe;
use Yajra\DataTables\Facades\DataTables;
use App\Events\SellCreatedOrModified;
use App\Exceptions\BusinessCentralSaleSyncFailed;
use App\Exceptions\BusinessCentralResponseException;
use App\Exceptions\BusinessCentralSaleReconciliationRequired;

class SellPosController extends Controller
{
    protected $dummyPaymentLine = [];

    private function bcCheckoutQuote(Request $request, array $input, int $businessId, bool $isDirectSale, ?Transaction $original = null): ?array
    {
        $settings = AdminSetting::first() ?? new AdminSetting();
        if (! $settings->business_central_pricing_checkout_enabled
            || ! $settings->business_central_enabled
            || (int) $settings->business_central_business_id !== $businessId) {
            return null;
        }
        try {
            if (! $settings->business_central_vat_enabled || ! BusinessCentralSaleSubmission::available()
                || trim((string) $settings->business_central_sales_codeunit_url) === '') {
                throw new \App\Exceptions\BusinessCentralConfigurationException('BC pricing requires synchronized BC VAT and guarded sales posting.');
            }
            if (($input['status'] ?? '') === 'final' && empty($input['is_suspend'])
                && BusinessCentralSaleSubmission::current() === null) {
                throw new \App\Exceptions\BusinessCentralConfigurationException('This sale must use guarded Business Central posting. Create a new sale or suspend it before finalizing.');
            }
            $ids = [];
            foreach ($input['products'] as $product) {
                if (! empty($product['transaction_sell_lines_id'])) {
                    $ids[] = (int) $product['transaction_sell_lines_id'];
                }
            }
            if ($ids && (! $original || count($ids) !== count(array_unique($ids))
                || $original->sell_lines()->whereIn('id', $ids)->count() !== count($ids))) {
                throw new \App\Exceptions\BusinessCentralConfigurationException('A sale line no longer belongs to this sale. Reload and try again.');
            }
            if ($ids) {
                $existingLines = $original->sell_lines()->whereIn('id', $ids)->get()->keyBy('id');
                foreach ($input['products'] as $product) {
                    if (! empty($product['transaction_sell_lines_id'])) {
                        $line = $existingLines[(int) $product['transaction_sell_lines_id']];
                        if ((int) $line->product_id !== (int) ($product['product_id'] ?? 0)
                            || (int) $line->variation_id !== (int) ($product['variation_id'] ?? 0)) {
                            throw new \App\Exceptions\BusinessCentralConfigurationException('A sale line item changed. Remove and add the item again.');
                        }
                    }
                }
            }
            $date = ! empty($input['transaction_date'])
                ? $this->productUtil->uf_date($input['transaction_date'], true)
                : ($original ? $original->transaction_date : now());
            $date = \Carbon\Carbon::parse($date)->toDateString();
            $user = $request->user();
            $mobile = $request->attributes->get('bc_mobile_sale') === true;
            $pricePermission = $isDirectSale ? 'edit_product_price_from_sale_screen' : 'edit_product_price_from_pos_screen';
            $discountPermission = $isDirectSale ? 'edit_product_discount_from_sale_screen' : 'edit_product_discount_from_pos_screen';
            $canEditPrice = $user->can($pricePermission)
                || ($mobile && $user->can('edit_product_price_from_sale_screen'));
            $canEditDiscount = $user->can($discountPermission)
                || ($mobile && $user->can('edit_product_discount_from_sale_screen'));

            return app(BusinessCentralCheckoutQuoteService::class)->validate(
                $settings, $businessId, (int) ($input['contact_id'] ?? 0), $date,
                $input['products'], $input['final_total'] ?? null, $canEditPrice, $canEditDiscount
            );
        } catch (\App\Exceptions\BusinessCentralConfigurationException $exception) {
            throw \Illuminate\Validation\ValidationException::withMessages(['products' => $exception->getMessage()]);
        }
    }

    private function validateBcCheckoutVat(?array $checkout, array $products): void
    {
        if ($checkout === null) {
            return;
        }
        try {
            app(BusinessCentralCheckoutQuoteService::class)->validateVatAmounts($checkout['quote'], $products);
        } catch (\App\Exceptions\BusinessCentralConfigurationException $exception) {
            throw \Illuminate\Validation\ValidationException::withMessages(['products' => $exception->getMessage()]);
        }
    }

    protected function getMissingSubmittedVariationIds(array $products, int $business_id): array
    {
        $variation_ids = [];

        foreach ($products as $product) {
            if (! empty($product['variation_id'])) {
                $variation_ids[] = (int) $product['variation_id'];
            }

            if (! empty($product['combo']) && is_array($product['combo'])) {
                foreach ($product['combo'] as $combo_item) {
                    if (! empty($combo_item['variation_id'])) {
                        $variation_ids[] = (int) $combo_item['variation_id'];
                    }
                }
            }
        }

        $variation_ids = array_values(array_unique(array_filter($variation_ids)));

        if (empty($variation_ids)) {
            return [];
        }

        $existing_variation_ids = Variation::join('products as p', 'variations.product_id', '=', 'p.id')
            ->where('p.business_id', $business_id)
            ->whereIn('variations.id', $variation_ids)
            ->pluck('variations.id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->all();

        return array_values(array_diff($variation_ids, $existing_variation_ids));
    }

    /**
     * Resolve permissions with a DB fallback when permission cache is stale.
     */
    protected function userHasAnyPermission($user, array $permissionNames): bool
    {
        foreach ($permissionNames as $permission) {
            if ($user->can($permission)) {
                return true;
            }
        }

        $table_names = config('permission.table_names', []);
        $permissions_table = $table_names['permissions'] ?? 'permissions';
        $model_has_permissions_table = $table_names['model_has_permissions'] ?? 'model_has_permissions';
        $model_has_roles_table = $table_names['model_has_roles'] ?? 'model_has_roles';
        $role_has_permissions_table = $table_names['role_has_permissions'] ?? 'role_has_permissions';

        $permission_ids = DB::table($permissions_table)
            ->whereIn('name', $permissionNames)
            ->pluck('id');

        if ($permission_ids->isEmpty()) {
            return false;
        }

        $model_type = $user->getMorphClass();

        $has_direct_permission = DB::table($model_has_permissions_table)
            ->where('model_type', $model_type)
            ->where('model_id', $user->id)
            ->whereIn('permission_id', $permission_ids)
            ->exists();

        if ($has_direct_permission) {
            return true;
        }

        return DB::table($model_has_roles_table . ' as mhr')
            ->join($role_has_permissions_table . ' as rhp', 'mhr.role_id', '=', 'rhp.role_id')
            ->where('mhr.model_type', $model_type)
            ->where('mhr.model_id', $user->id)
            ->whereIn('rhp.permission_id', $permission_ids)
            ->exists();
    }

    /**
     * All Utils instance.
     */
    protected $contactUtil;

    protected $productUtil;

    protected $businessUtil;

    protected $transactionUtil;

    protected $cashRegisterUtil;

    protected $moduleUtil;

    protected $notificationUtil;

    protected $sellPostingAuditService;

    /**
     * Constructor
     *
     * @param  ProductUtils  $product
     * @return void
     */
    public function __construct(
        ContactUtil $contactUtil,
        ProductUtil $productUtil,
        BusinessUtil $businessUtil,
        TransactionUtil $transactionUtil,
        CashRegisterUtil $cashRegisterUtil,
        ModuleUtil $moduleUtil,
        NotificationUtil $notificationUtil,
        SellPostingAuditService $sellPostingAuditService
    ) {
        $this->contactUtil = $contactUtil;
        $this->productUtil = $productUtil;
        $this->businessUtil = $businessUtil;
        $this->transactionUtil = $transactionUtil;
        $this->cashRegisterUtil = $cashRegisterUtil;
        $this->moduleUtil = $moduleUtil;
        $this->notificationUtil = $notificationUtil;
        $this->sellPostingAuditService = $sellPostingAuditService;

        $this->dummyPaymentLine = ['method' => 'cash', 'amount' => 0, 'note' => '', 'card_transaction_number' => '', 'card_number' => '', 'card_type' => '', 'card_holder_name' => '', 'card_month' => '', 'card_year' => '', 'card_security' => '', 'cheque_number' => '', 'bank_account_number' => '',
            'is_return' => 0, 'transaction_no' => ''];
    }
    public static function forDropdown($business_id = null, $show_all = false)
{
    $query = User::select('id', 'first_name', 'last_name', 'username');

    if ($business_id) {
        $query->where('business_id', $business_id);
    }

    $users = $query->get();

    $dropdown = $users->mapWithKeys(function ($user) {
        return [
            $user->id => $user->first_name . ' ' . $user->last_name . ' (' . $user->username . ')'
        ];
    });

    if ($show_all) {
        return ["" => __("lang_v1.all")] + $dropdown->toArray();
    }

    return $dropdown;
}


    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        $business_locations = BusinessLocation::forDropdown($business_id, false);
        $customers = Contact::customersDropdown($business_id, false);

        $sales_representative = User::forDropdown($business_id, false, false, true);

        $is_cmsn_agent_enabled = request()->session()->get('business.sales_cmsn_agnt');
        $commission_agents = [];
        if (!empty($is_cmsn_agent_enabled)) {
            $commission_agents = User::forDropdown($business_id, false, true, true);
        }

        $is_tables_enabled = $this->transactionUtil->isModuleEnabled('tables');
        $is_service_staff_enabled = $this->transactionUtil->isModuleEnabled('service_staff');

        //Service staff filter
        $service_staffs = null;
        if ($is_service_staff_enabled) {
            $service_staffs = $this->productUtil->serviceStaffDropdown($business_id);
        }

        $is_types_service_enabled = $this->moduleUtil->isModuleEnabled('types_of_service');

        $shipping_statuses = $this->transactionUtil->shipping_statuses();

        return view('sale_pos.index')->with(compact('business_locations', 'customers', 'sales_representative', 'is_cmsn_agent_enabled', 'commission_agents', 'service_staffs', 'is_tables_enabled', 'is_service_staff_enabled', 'is_types_service_enabled', 'shipping_statuses'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        $business_id = request()->session()->get('user.business_id');
        $user = auth()->user();
        $bc_recovery_reference = strtoupper(str_replace('-', '', (string) request()->query('bc_recovery', '')));
        $bc_recovery_snapshot = null;
        if ($bc_recovery_reference !== '') {
            $this->authorize('admin');
            try {
                [$recoveryGuard, $bc_recovery_snapshot] = app(BusinessCentralCashSaleRecovery::class)
                    ->heldSubmission($bc_recovery_reference, (int) $business_id);
                if ((int) $recoveryGuard->user_id !== (int) $user->id) {
                    throw new \RuntimeException('The original cashier must perform this recovery.');
                }
            } catch (\RuntimeException $error) {
                abort(422, $error->getMessage());
            }
        }

        $has_pos_create_permission = $this->userHasAnyPermission($user, ['superadmin', 'sell.create', 'direct_sell.access']);
        $has_repair_create_permission = $this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module')
            && $this->userHasAnyPermission($user, ['repair.create']);

        if (!($has_pos_create_permission || $has_repair_create_permission)) {
            abort(403, 'Unauthorized action.');
        }

        //Check if subscribed or not, then check for users quota
        if (!$this->moduleUtil->isSubscribed($business_id)) {
            return $this->moduleUtil->expiredResponse(action([\App\Http\Controllers\HomeController::class, 'index']));
        } elseif (!$this->moduleUtil->isQuotaAvailable('invoices', $business_id)) {
            return $this->moduleUtil->quotaExpiredResponse('invoices', $business_id, action([\App\Http\Controllers\SellPosController::class, 'index']));
        }

        //like:repair
        $sub_type = request()->get('sub_type');

        //Check if there is a open register, if no then redirect to Create Register screen.
        if ($this->cashRegisterUtil->countOpenedRegister() == 0) {
            return redirect()->action([\App\Http\Controllers\CashRegisterController::class, 'create'], ['sub_type' => $sub_type]);
        }

        $register_details = $this->cashRegisterUtil->getCurrentCashRegister(auth()->user()->id);

        $business_details = $this->businessUtil->getDetails($business_id);
        $taxes = TaxRate::forBusinessDropdown($business_id, true, true);

        $payment_lines[] = $this->dummyPaymentLine;

        $default_location = !empty($register_details->location_id) ? BusinessLocation::findOrFail($register_details->location_id) : null;

        $business_locations = BusinessLocation::forDropdown($business_id, false, true);
        $bl_attributes = $business_locations['attributes'];
        $business_locations = $business_locations['locations'];
        if ($default_location && ! $business_locations->has($default_location->id)) {
            return response()->view('cash_register.location_access', [], 403);
        }

        //set first location as default locaton
        if (empty($default_location)) {
            foreach ($business_locations as $id => $name) {
                $default_location = BusinessLocation::findOrFail($id);
                break;
            }

        }

        $pos_location_customer_defaults = $this->contactUtil->getPosLocationDefaults(
            $business_details, $business_locations->keys()->all()
        );
        $initial_customer_default = $pos_location_customer_defaults[$default_location->id ?? 0] ?? [
            'customer' => $this->contactUtil->getPosDefaultCustomer($business_details), 'unavailable' => false,
        ];
        $walk_in_customer = $initial_customer_default['customer'];
        $pos_default_customer_unavailable = $initial_customer_default['unavailable'];

        $bcService = app(BusinessCentralSyncService::class);
        $bc_submission_guard = $bcService->enabledFor((int) $business_id)
            && BusinessCentralSaleSubmission::available();
        $bc_branch_routing = $bcService->routesCustomerLocationsFor((int) $business_id);
        $bc_branch_locations = $bc_branch_routing
            ? $bcService->saleLocationOptions((int) $business_id, $user->permitted_locations())
            : [];

        $payment_types = $this->productUtil->payment_types(null, true, $business_id);

        //Shortcuts
        $shortcuts = json_decode($business_details->keyboard_shortcuts, true);
        $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);
        $pos_card_disabled = !empty($pos_settings['disable_card']);

        $commsn_agnt_setting = $business_details->sales_cmsn_agnt;
        $commission_agent = [];
        if ($commsn_agnt_setting == 'user') {
            $commission_agent = User::forDropdown($business_id, false);
        } elseif ($commsn_agnt_setting == 'cmsn_agnt') {
            $commission_agent = User::saleCommissionAgentsDropdown($business_id, false);
        }

        //If brands, category are enabled then send else false.
        $categories = (request()->session()->get('business.enable_category') == 1) ? Category::catAndSubCategories($business_id) : false;
        $brands = (request()->session()->get('business.enable_brand') == 1) ? Brands::forDropdown($business_id)
            ->prepend(__('lang_v1.all_brands'), 'all') : false;

        $change_return = array_replace($this->dummyPaymentLine,
            TransactionPayment::resolveChangeReturnDefaults((int) $business_id, $default_location));

        $types = Contact::getContactTypes();
        $customer_groups = CustomerGroup::forDropdown($business_id);

        //Accounts
        $accounts = [];
        if ($this->moduleUtil->isModuleEnabled('account')) {
            $accounts = Account::forDropdown($business_id, true, false, true);
        }

        //Selling Price Group Dropdown
        $price_groups = SellingPriceGroup::forDropdown($business_id);

        $default_price_group_id = !empty($default_location->selling_price_group_id) && array_key_exists($default_location->selling_price_group_id, $price_groups) ? $default_location->selling_price_group_id : null;

        //Types of service
        $types_of_service = [];
        if ($this->moduleUtil->isModuleEnabled('types_of_service')) {
            $types_of_service = TypesOfService::forDropdown($business_id);
        }

        $shipping_statuses = $this->transactionUtil->shipping_statuses();

        $default_datetime = $this->businessUtil->format_date('now', true);

        $featured_products = !empty($default_location) ? $default_location->getFeaturedProducts() : [];

        //pos screen view from module
        $pos_module_data = $this->moduleUtil->getModuleData('get_pos_screen_view', ['sub_type' => $sub_type, 'job_sheet_id' => request()->get('job_sheet_id')]);
        $invoice_layouts = InvoiceLayout::forDropdown($business_id);

        $invoice_schemes = InvoiceScheme::forDropdown($business_id);
        $default_invoice_schemes = InvoiceScheme::getDefault($business_id);

        $edit_discount = auth()->user()->can('edit_product_discount_from_pos_screen');
        $edit_price = auth()->user()->can('edit_product_price_from_pos_screen');

        //Added check because $users is of no use if enable_contact_assign if false
        $users = config('constants.enable_contact_assign') ? User::forDropdown($business_id, false, false, false, true) : [];
        return view('sale_pos.create')
            ->with(compact(
                'edit_discount',
                'edit_price',
                'business_locations',
                'bl_attributes',
                'business_details',
                'taxes',
                'payment_types',
                'walk_in_customer',
                'pos_default_customer_unavailable',
                'pos_location_customer_defaults',
                'payment_lines',
                'default_location',
                'shortcuts',
                'commission_agent',
                'categories',
                'brands',
                'pos_settings',
                'pos_card_disabled',
                'change_return',
                'types',
                'customer_groups',
                'accounts',
                'price_groups',
                'types_of_service',
                'default_price_group_id',
                'shipping_statuses',
                'default_datetime',
                'featured_products',
                'sub_type',
                'pos_module_data',
                'invoice_schemes',
                'default_invoice_schemes',
                'invoice_layouts',
                'users',
                'bc_branch_routing',
                'bc_branch_locations',
                'bc_submission_guard',
                'bc_recovery_reference',
                'bc_recovery_snapshot',
            ));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $businessId = (int) $request->session()->get('user.business_id');
        $userId = (int) $request->session()->get('user.id');
        $recoveryReference = strtoupper(str_replace('-', '', (string) $request->input('bc_recovery_reference', '')));
        $guarded = BusinessCentralSaleSubmission::available()
            && app(BusinessCentralSyncService::class)->enabledFor($businessId)
            && $request->input('status') === 'final'
            && ! $request->boolean('is_suspend')
            && ($request->input('type') ?: 'sell') === 'sell'
            && $request->input('sub_type') !== 'subscription_invoice';
        if (! $guarded) {
            if ($recoveryReference !== '') {
                return $this->submissionFailure($request, 'A recovered sale must be finalized with Business Central enabled.');
            }
            return $this->directSaleResult($request, $this->storeSale($request));
        }

        if (! $this->userHasAnyPermission(auth()->user(), ['sell.create', 'direct_sell.access', 'so.create'])) {
            abort(403, 'Unauthorized action.');
        }

        $recovery = null;
        if ($recoveryReference !== '') {
            $this->authorize('admin');
            try {
                if (! $request->boolean('bc_recovery_confirmed')
                    || ! Schema::hasTable('bc_sale_guard_resolutions')) {
                    throw new \RuntimeException('Confirm the original sale and payment checks before recovering it.');
                }
                $settings = AdminSetting::firstOrFail();
                if (! $settings->business_central_require_sale_sync) {
                    throw new \RuntimeException('Strict Business Central posting must be enabled for this recovery.');
                }
                $recovery = app(BusinessCentralCashSaleRecovery::class);
                [$recoveryGuard, $snapshot] = $recovery->heldSubmission($recoveryReference, $businessId);
                if ((int) $recoveryGuard->user_id !== $userId) {
                    throw new \RuntimeException('The original cashier must perform this recovery.');
                }
                $recovery->verifyInput($request->all(), $snapshot);
                $customerNumber = BusinessCentralMapping::where('business_id', $businessId)
                    ->where('entity_type', 'customer')->where('local_id', $snapshot['contact_id'])->value('bc_number');
                $status = (new BusinessCentralClient($settings))->saleGuardStatus($recoveryReference);
                if (($status['success'] ?? null) !== true || ($status['found'] ?? null) !== true
                    || ($status['completed'] ?? null) !== false || empty($status['externalDocumentNumber'])
                    || ! empty($status['postedInvoiceNumber']) || ! $customerNumber
                    || ($status['customerNumber'] ?? null) !== $customerNumber) {
                    throw new \RuntimeException('Business Central did not confirm the expected incomplete original guard.');
                }
                $request->attributes->set('bc_recovery_snapshot', $snapshot);
                $request->attributes->set('bc_recovery_original_invoice', $status['externalDocumentNumber']);
            } catch (\RuntimeException|\Illuminate\Http\Client\ConnectionException $error) {
                \Log::warning('Business Central cash recovery verification failed.', ['reference' => $recoveryReference, 'error' => $error->getMessage()]);
                return $this->submissionFailure($request, $error->getMessage());
            }
        }

        $submission = $request->attributes->get('bc_sale_submission');
        $owned = false;
        if ($submission instanceof BusinessCentralSaleSubmission
            && $submission === BusinessCentralSaleSubmission::current()
            && $submission->belongsTo($businessId, $userId)) {
            if ($recovery !== null) {
                return $this->submissionFailure($request, 'Recovery must be submitted from the POS recovery form.');
            }
            $postingKey = $submission->postingKey;
        } else {
            try {
                $postingKey = $recovery !== null
                    ? BusinessCentralSaleSubmission::recoverySaleKey($businessId, $recoveryReference)
                    : BusinessCentralSaleSubmission::webKey(
                        (string) $request->input('bc_submission_token', ''),
                        $businessId,
                        $userId
                    );
            } catch (\RuntimeException $error) {
                return $this->submissionFailure($request, $error->getMessage());
            }
            try {
                $submission = BusinessCentralSaleSubmission::acquire(
                    $postingKey, $businessId, $userId, false, $recovery !== null ? $recoveryReference : null,
                    $recovery !== null ? $recoveryGuard->recovery_snapshot : null
                );
            } catch (\Illuminate\Database\QueryException $error) {
                throw $error;
            } catch (\RuntimeException $error) {
                \Log::warning('Business Central sale reservation failed.', ['posting_key' => $postingKey, 'error' => $error->getMessage()]);
                return $this->submissionFailure($request, $error->getMessage());
            }
            if ($submission === null) {
                if ($recovery !== null) {
                    try {
                        $recovery->complete($recoveryReference, $businessId, $userId);
                    } catch (\RuntimeException $error) {
                        \Log::error('Business Central cash recovery reconciliation failed.', ['reference' => $recoveryReference, 'error' => $error->getMessage()]);
                        return $this->submissionFailure($request, 'The recovery may have posted. Check its POS and BC records before taking further action.', false, null, true);
                    }
                }
                $outcome = BusinessCentralSaleSubmission::duplicateOutcome($postingKey, $businessId, $userId);
                return $this->submissionFailure(
                    $request,
                    $outcome['message'],
                    $outcome['completed'],
                    null,
                    $outcome['held']
                );
            }
            $owned = true;
        }

        $request->attributes->set('bc_posting_key', $postingKey);
        try {
            if ($owned) {
                $submission->saveRecoverySnapshot($request->all(), 'web');
            }
            $result = $this->storeSale($request);
            if ($owned && $request->boolean('is_direct_sale')
                && $result instanceof \Illuminate\Http\RedirectResponse
                && Transaction::where('bc_posting_key', $postingKey)->exists()) {
                $result->with('bc_submission_completed', [
                    'storage_key' => 'bc_sale_submission_'.$businessId.'_'.$userId,
                    'token' => (string) $request->input('bc_submission_token'),
                ]);
                $this->markDirectSaleCompleted($result, (string) $request->input('bc_submission_token'));
            }

        } finally {
            if ($owned) {
                $submission->finish();
            }
        }
        if ($recovery !== null) {
            try {
                $recovery->complete($recoveryReference, $businessId, $userId);
            } catch (\RuntimeException $error) {
                \Log::error('Business Central cash recovery reconciliation failed.', ['reference' => $recoveryReference, 'error' => $error->getMessage()]);
                return $this->submissionFailure($request, 'The recovery may have posted. Check its POS and BC records before taking further action.', false, null, true);
            }
        }

        return $this->directSaleResult($request, $result);
    }

    private function directSaleResult(Request $request, $result)
    {
        if ($request->boolean('is_direct_sale') && $request->expectsJson()
            && $result instanceof \Illuminate\Http\RedirectResponse) {
            return response()->json(['redirect_url' => $result->getTargetUrl()]);
        }

        return $result;
    }

    private function validatedCustomerKraPin(Request $request, int $businessId): ?string
    {
        if (! app(BusinessCentralSyncService::class)->capturesCustomerKraPinFor($businessId)) {
            return null;
        }

        $pin = strtoupper(trim((string) $request->input('customer_kra_pin')));
        $request->merge(['customer_kra_pin' => $pin]);
        $request->validate([
            'customer_kra_pin' => ['nullable', 'regex:/\A[A-Z][0-9]{9}[A-Z]\z/i'],
        ], [
            'customer_kra_pin.regex' => __('sale.customer_kra_pin_format_error'),
        ]);

        return $pin !== '' ? $pin : null;
    }

    private function submissionFailure(Request $request, string $message, bool $completed = false, ?bool $direct = null, bool $held = false)
    {
        $output = [
            'success' => 0,
            'msg' => $message,
            'integration' => 'business_central',
            'toast_type' => 'error',
            'business_central_notice' => $completed
                ? 'The saved sale was not submitted again.'
                : 'Check the sale and reconcile Business Central before retrying.',
            'bc_submission_completed' => $completed,
            'bc_submission_held' => $held,
        ];

        if ($request->expectsJson() || ! ($direct ?? $request->boolean('is_direct_sale'))) {
            return $output;
        }
        $result = redirect()->back()->with('status', $output);
        if ($completed) {
            $result->with('bc_submission_completed', [
                'storage_key' => 'bc_sale_submission_'.(int) $request->session()->get('user.business_id')
                    .'_'.(int) $request->session()->get('user.id'),
                'token' => (string) $request->input('bc_submission_token'),
            ]);
            $this->markDirectSaleCompleted($result, (string) $request->input('bc_submission_token'));
        }

        return $result;
    }

    private function markDirectSaleCompleted(\Illuminate\Http\RedirectResponse $result, string $token): void
    {
        $parts = explode('#', $result->getTargetUrl(), 2);
        $fragment = '#bc-sale-completed='.$token;
        if (isset($parts[1])) {
            $fragment .= '&return='.rawurlencode($parts[1]);
        }
        $result->setTargetUrl($parts[0].$fragment);
    }

    private function storeSale(Request $request)
    {
        if (!$this->userHasAnyPermission(auth()->user(), ['sell.create', 'direct_sell.access', 'so.create'])) {
            abort(403, 'Unauthorized action.');
        }

        $is_direct_sale = false;
        if (!empty($request->input('is_direct_sale'))) {
            $is_direct_sale = true;
        }

        //Check if there is a open register, if no then redirect to Create Register screen.
        if (!$is_direct_sale && $this->cashRegisterUtil->countOpenedRegister() == 0) {
            return redirect()->action([\App\Http\Controllers\CashRegisterController::class, 'create']);
        }

        $businessCentralSync = null;
        $bcCheckout = null;
        $transactionLevel = DB::transactionLevel();

        try {
            $input = $request->except('_token');
            $input['customer_kra_pin'] = $this->validatedCustomerKraPin($request, (int) $request->session()->get('user.business_id'));
            if (($input['type'] ?? 'sell') === 'sell') {
                unset($input['invoice_no']);
                if ($request->attributes->has('bc_reserved_invoice_number')) {
                    $input['invoice_no'] = $request->attributes->get('bc_reserved_invoice_number');
                }
            }
            $input['is_credit_sale'] = $request->boolean('is_credit_sale') ? 1 : 0;
            $bcInvoicePayments = $is_direct_sale
                && ($input['type'] ?? 'sell') === 'sell'
                && app(BusinessCentralSyncService::class)->enabledFor((int) $request->session()->get('user.business_id'));
            if ($bcInvoicePayments) {
                $input['payment'] = [];
                $input['change_return'] = 0;
                $input['payment_status'] = 'due';
            }

            // Diagnostic: log presence/count of products in incoming finalize request
            try {
                $diag_user_id = $request->session()->get('user.id');
                $diag_products_count = isset($input['products']) && is_array($input['products']) ? count($input['products']) : 0;
                \Log::info('SellPosController::store entered', ['has_products' => $diag_products_count > 0, 'product_count' => $diag_products_count, 'user_id' => $diag_user_id]);
            } catch (\Exception $e) {
                // swallow diagnostics errors
            }

            $input['is_quotation'] = 0;
            //status is send as quotation from Add sales screen.
            if ($input['status'] == 'quotation') {
                $input['status'] = 'draft';
                $input['is_quotation'] = 1;
                $input['sub_status'] = 'quotation';
            } elseif ($input['status'] == 'proforma') {
                $input['status'] = 'draft';
                $input['sub_status'] = 'proforma';
            }

            //Add change return
            $change_return = $this->prepareChangeReturn($input, (int) $request->session()->get('user.business_id'), $input['location_id'] ?? null, ! $is_direct_sale);

            //Check Customer credit limit
            $is_credit_limit_exeeded = $this->transactionUtil->isCustomerCreditLimitExeeded($input);

            if ($is_credit_limit_exeeded !== false) {
                $credit_limit_amount = $this->transactionUtil->num_f($is_credit_limit_exeeded, true);
                $output = ['success' => 0,
                    'msg' => __('lang_v1.cutomer_credit_limit_exeeded', ['credit_limit' => $credit_limit_amount]),
                ];
                if (!$is_direct_sale) {
                    return $output;
                } else {
                    return redirect()
                        ->action([\App\Http\Controllers\SellController::class, 'index'])
                        ->with('status', $output);
                }
            }

            if (!empty($input['products'])) {
                $business_id = $request->session()->get('user.business_id');

                $missing_variation_ids = $this->getMissingSubmittedVariationIds($input['products'], $business_id);
                if (! empty($missing_variation_ids)) {
                    $user_id = $request->session()->get('user.id');
                    \Log::warning('SellPosController::store rejected missing variation ids', [
                        'user_id' => $user_id,
                        'business_id' => $business_id,
                        'missing_variation_ids' => $missing_variation_ids,
                    ]);

                    $output = [
                        'success' => 0,
                        'msg' => __('lang_v1.some_error_in_input_field') ?: 'One or more selected products are no longer available. Refresh the product list and try again.',
                    ];

                    if (! $is_direct_sale) {
                        return $output;
                    }

                    return redirect()
                        ->back()
                        ->with('status', $output);
                }

                //Check if subscribed or not, then check for users quota
                if (!$this->moduleUtil->isSubscribed($business_id)) {
                    return $this->moduleUtil->expiredResponse();
                } elseif (!$this->moduleUtil->isQuotaAvailable('invoices', $business_id)) {
                    return $this->moduleUtil->quotaExpiredResponse('invoices', $business_id, action([\App\Http\Controllers\SellPosController::class, 'index']));
                }

                $user_id = $request->session()->get('user.id');

                $bcService = app(BusinessCentralSyncService::class);
                if ($bcService->routesCustomerLocationsFor((int) $business_id)) {
                    $locationError = $bcService->saleLocationError(
                        (int) $business_id,
                        (int) ($input['contact_id'] ?? 0),
                        (int) ($input['location_id'] ?? 0),
                        auth()->user()->permitted_locations(),
                        (string) ($input['bc_routing_location_code'] ?? '')
                    );
                    if ($locationError !== null) {
                        $output = ['success' => 0, 'msg' => $locationError, 'integration' => 'business_central', 'toast_type' => 'error'];

                        return $is_direct_sale ? redirect()->back()->with('status', $output) : $output;
                    }
                }

                //With BC enabled, book the Add Sale at the POS location mapped
                //to the customer's BC Location Code so stock reduces there and
                //the sale belongs to that location/branch on both sides.
                if (! $bcService->routesCustomerLocationsFor((int) $business_id) && $is_direct_sale && ! empty($input['contact_id'])) {
                    $bcSaleLocationId = $bcService
                        ->posLocationIdForContact((int) $business_id, (int) $input['contact_id']);
                    if (! empty($bcSaleLocationId) && (int) $input['location_id'] !== $bcSaleLocationId) {
                        \Log::info('Business Central customer location applied to sale.', [
                            'contact_id' => $input['contact_id'],
                            'from_location_id' => $input['location_id'],
                            'to_location_id' => $bcSaleLocationId,
                        ]);
                        $input['location_id'] = $bcSaleLocationId;
                    }
                }

                if (! BusinessLocation::where('business_id', $business_id)->active()->whereKey($input['location_id'] ?? null)->exists()
                    || ! User::can_access_this_location($input['location_id'] ?? null, $business_id)) {
                    $output = ['success' => 0, 'msg' => __('lang_v1.no_location_access_found')];

                    return $is_direct_sale ? redirect()->back()->with('status', $output) : $output;
                }

                if (($input['type'] ?? 'sell') === 'sell') {
                    $bcCheckout = $this->bcCheckoutQuote($request, $input, (int) $business_id, $is_direct_sale);
                }
                $discount = ['discount_type' => $input['discount_type'],
                    'discount_amount' => $input['discount_amount'],
                ];
                $bc_invoice_total = \App\Services\BusinessCentralVatService::forCurrentSettings()->validateSaleInput((int) $business_id, $input);
                $this->validateBcCheckoutVat($bcCheckout, $input['products']);
                $invoice_total = $bc_invoice_total ?? $this->productUtil->calculateInvoiceTotal($input['products'], $input['tax_rate_id'], $discount);
                if ($request->attributes->has('bc_recovery_snapshot')) {
                    $snapshot = $request->attributes->get('bc_recovery_snapshot');
                    app(BusinessCentralCashSaleRecovery::class)->verifyInput($input, $snapshot);
                    if (! is_array($invoice_total) || ! isset($invoice_total['final_total'])
                        || abs((float) $invoice_total['final_total'] - $this->productUtil->num_uf($snapshot['final_total'])) > 0.000001) {
                        throw new \RuntimeException('The calculated recovery total does not match the original sale.');
                    }
                }

                $submission = BusinessCentralSaleSubmission::current();
                if ($submission && DB::transactionLevel() === 0 && empty($input['invoice_no'])) {
                    $input['invoice_no'] = $this->transactionUtil->reserveFinalInvoiceNumber(
                        $business_id, $input['location_id'], $input['invoice_scheme_id'] ?? null
                    );
                    if ($request->attributes->has('bc_recovery_original_invoice')
                        && (strcasecmp($input['invoice_no'], $request->attributes->get('bc_recovery_original_invoice')) === 0
                            || Transaction::where('business_id', $business_id)->where('invoice_no', $input['invoice_no'])->exists())) {
                        throw new \RuntimeException('The reserved recovery invoice number is already in use.');
                    }
                    $submission->saveRecoverySnapshot(array_replace($request->all(), [
                        'invoice_no' => $input['invoice_no'],
                        'location_id' => $input['location_id'],
                    ]), 'web');
                }

                if (DB::transactionLevel() === 0 && ($input['type'] ?? 'sell') === 'sell' && $input['status'] === 'final') {
                    $this->transactionUtil->ensureSellPaymentReferenceCount($business_id);
                }
                DB::beginTransaction();

                if (empty($request->input('transaction_date'))) {
                    $input['transaction_date'] = \Carbon::now();
                } else {
                    $input['transaction_date'] = $this->productUtil->uf_date($request->input('transaction_date'), true);
                }
                if ($is_direct_sale) {
                    $input['is_direct_sale'] = 1;
                }

                //Set commission agent
                $input['commission_agent'] = !empty($request->input('commission_agent')) ? $request->input('commission_agent') : null;
                $commsn_agnt_setting = $request->session()->get('business.sales_cmsn_agnt');
                if ($commsn_agnt_setting == 'logged_in_user') {
                    $input['commission_agent'] = $user_id;
                }

                if (isset($input['exchange_rate']) && $this->transactionUtil->num_uf($input['exchange_rate']) == 0) {
                    $input['exchange_rate'] = 1;
                }

                //Customer group details
                $contact_id = $request->get('contact_id', null);
                $cg = $this->contactUtil->getCustomerGroup($business_id, $contact_id);
                $input['customer_group_id'] = (empty($cg) || empty($cg->id)) ? null : $cg->id;

                //set selling price group id
                $price_group_id = $request->has('price_group') ? $request->input('price_group') : null;

                //If default price group for the location exists
                $price_group_id = $price_group_id == 0 && $request->has('default_price_group') ? $request->input('default_price_group') : $price_group_id;

                $input['is_suspend'] = isset($input['is_suspend']) && 1 == $input['is_suspend'] ? 1 : 0;
                if ($input['is_suspend']) {
                    $input['sale_note'] = !empty($input['additional_notes']) ? $input['additional_notes'] : null;
                }

                //Generate reference number
                if (!empty($input['is_recurring'])) {
                    //Update reference count
                    $ref_count = $this->transactionUtil->setAndGetReferenceCount('subscription');
                    $input['subscription_no'] = $this->transactionUtil->generateReferenceNumber('subscription', $ref_count);
                }

                if (!empty($request->input('invoice_scheme_id'))) {
                    $input['invoice_scheme_id'] = $request->input('invoice_scheme_id');
                }

                //Types of service
                if ($this->moduleUtil->isModuleEnabled('types_of_service')) {
                    $input['types_of_service_id'] = $request->input('types_of_service_id');
                    $price_group_id = !empty($request->input('types_of_service_price_group')) ? $request->input('types_of_service_price_group') : $price_group_id;
                    $input['packing_charge'] = !empty($request->input('packing_charge')) ?
                    $this->transactionUtil->num_uf($request->input('packing_charge')) : 0;
                    $input['packing_charge_type'] = $request->input('packing_charge_type');
                    $input['service_custom_field_1'] = !empty($request->input('service_custom_field_1')) ?
                    $request->input('service_custom_field_1') : null;
                    $input['service_custom_field_2'] = !empty($request->input('service_custom_field_2')) ?
                    $request->input('service_custom_field_2') : null;
                    $input['service_custom_field_3'] = !empty($request->input('service_custom_field_3')) ?
                    $request->input('service_custom_field_3') : null;
                    $input['service_custom_field_4'] = !empty($request->input('service_custom_field_4')) ?
                    $request->input('service_custom_field_4') : null;
                    $input['service_custom_field_5'] = !empty($request->input('service_custom_field_5')) ?
                    $request->input('service_custom_field_5') : null;
                    $input['service_custom_field_6'] = !empty($request->input('service_custom_field_6')) ?
                    $request->input('service_custom_field_6') : null;
                }

                if ($request->input('additional_expense_value_1') != '') {
                    $input['additional_expense_key_1'] = $request->input('additional_expense_key_1');
                    $input['additional_expense_value_1'] = $request->input('additional_expense_value_1');
                }

                if ($request->input('additional_expense_value_2') != '') {
                    $input['additional_expense_key_2'] = $request->input('additional_expense_key_2');
                    $input['additional_expense_value_2'] = $request->input('additional_expense_value_2');
                }

                if ($request->input('additional_expense_value_3') != '') {
                    $input['additional_expense_key_3'] = $request->input('additional_expense_key_3');
                    $input['additional_expense_value_3'] = $request->input('additional_expense_value_3');
                }

                if ($request->input('additional_expense_value_4') != '') {
                    $input['additional_expense_key_4'] = $request->input('additional_expense_key_4');
                    $input['additional_expense_value_4'] = $request->input('additional_expense_value_4');
                }

                $input['selling_price_group_id'] = $price_group_id;

                if ($this->transactionUtil->isModuleEnabled('tables')) {
                    $input['res_table_id'] = request()->get('res_table_id');
                }
                if ($this->transactionUtil->isModuleEnabled('service_staff')) {
                    $input['res_waiter_id'] = request()->get('res_waiter_id');
                }

                if ($this->transactionUtil->isModuleEnabled('kitchen')) {
                    $input['is_kitchen_order'] = request()->get('is_kitchen_order');
                }

                //upload document
                $input['document'] = $this->transactionUtil->uploadFile($request, 'sell_document', 'documents');

                $transaction = $this->transactionUtil->createSellTransaction($business_id, $input, $invoice_total, $user_id);
                if ($request->attributes->has('bc_posting_key')) {
                    $transaction->bc_posting_key = $request->attributes->get('bc_posting_key');
                    $transaction->save();
                }
                if ($bcService->routesCustomerLocationsFor((int) $business_id)) {
                    $transaction->bc_sale_location_code = $bcService->mappedSaleLocationCode((int) $business_id, (int) $input['location_id']);
                    if (empty($transaction->bc_sale_location_code)
                        || strcasecmp($transaction->bc_sale_location_code, (string) ($input['bc_routing_location_code'] ?? '')) !== 0) {
                        throw new BusinessCentralSaleSyncFailed('The sale location mapping changed while the sale was being saved. Please reload and try again.');
                    }
                    $transaction->save();
                }

                //Upload Shipping documents
                Media::uploadMedia($business_id, $transaction, $request, 'shipping_documents', false, 'shipping_document');

                $this->transactionUtil->createOrUpdateSellLines($transaction, $input['products'], $input['location_id'], false, null, [
                    'bc_line_net_amount' => 'bc_line_net_amount', 'bc_line_vat_amount' => 'bc_line_vat_amount', 'bc_line_total' => 'bc_line_total',
                    'bc_line_discount_amount' => 'bc_line_discount_amount',
                ], true, $bcCheckout['pricingLines'] ?? null);

                if (!empty($input['is_credit_sale'])) {
                    app(\App\Services\PosCashCheckout::class)->validateCreditSale($transaction, [], true);
                }
                if (!$is_direct_sale && !$transaction->is_suspend && empty($input['is_credit_sale']) && ($input['status'] ?? '') === 'final') {
                    $cashChange = app(\App\Services\PosCashCheckout::class)->change(
                        $input['payment'] ?? [], (float) $transaction->final_total, $change_return['method'] ?? '',
                        $bcService->retainsManualMpesaExcessFor((int) $business_id)
                    );
                    if ($cashChange !== null) {
                        $input['change_return'] = $cashChange;
                    }
                }

                $change_return['amount'] = $input['change_return'] ?? 0;
                $change_return['is_return'] = 1;

                $input['payment'][] = $change_return;

                $is_credit_sale = isset($input['is_credit_sale']) && $input['is_credit_sale'] == 1 ? true : false;

                if (!$bcInvoicePayments && !$transaction->is_suspend && !empty($input['payment']) && !$is_credit_sale) {
                    $this->transactionUtil->createOrUpdatePaymentLines($transaction, $input['payment']);
                }

                // Server-side safeguard: if sale is being finalized, ensure balance is zero and any MPESA payments are confirmed
                if (!$bcInvoicePayments && !$is_credit_sale && isset($input['status']) && $input['status'] == 'final') {
                    // Calculate total paid from posted payment lines (exclude change_return / is_return)
                    $totalPaid = 0;
                    foreach ($input['payment'] as $pl) {
                        if (isset($pl['is_return']) && $pl['is_return'] == 1) {
                            continue;
                        }
                        $amt = isset($pl['amount']) ? $this->transactionUtil->num_uf($pl['amount']) : 0;
                        $totalPaid += $amt;
                    }

                    // If balance remains, prevent finalize
                    $balance = round((float) $transaction->final_total - $totalPaid, 8);
                    if ($balance > 0) {
                        DB::rollBack();
                        $bal_text = $this->transactionUtil->num_f($balance, true);
                        $output = ['success' => 0, 'msg' => __('sale.finalize_balance_not_zero') ?: 'Cannot finalize sale: balance is not zero'];
                        $output['msg'] .= ' (Balance due: ' . $bal_text . ')';
                        // Log the response so we can debug client-side generic error messages
                        \Log::info('SellPosController::store returning (balance_not_zero)', ['output' => $output, 'user_id' => $user_id ?? null]);
                        if (!$is_direct_sale) {
                            return $output;
                        } else {
                            return redirect()->back()->with('status', $output);
                        }
                    }

                    // Ensure any MPESA payment lines are confirmed by Safaricom
                    foreach ($input['payment'] as $pl) {
                        if (isset($pl['method']) && $pl['method'] === 'mpesa') {
                            // Require phone number when using MPESA as payment method
                            $phoneProvided = !empty($pl['mpesa_phone'])
                                ? $pl['mpesa_phone']
                                : (!empty($pl['phone_number']) ? $pl['phone_number'] : ($request->input('contact_phone') ?? null));

                                // If phone is missing from user input, try to use the phone recorded on the mpesa_payments row
                                $checkoutRequestId = $pl['checkout_request_id'] ?? '';
                                if (empty($phoneProvided) && !empty($checkoutRequestId)) {
                                    try {
                                        $mpesaRec = \App\MpesaPayment::where('checkout_request_id', $checkoutRequestId)->first();
                                        if ($mpesaRec && !empty($mpesaRec->phone_number)) {
                                            $phoneProvided = $mpesaRec->phone_number;
                                            \Log::info('SellPosController::store using phone from mpesa_payments', ['checkout_request_id' => $checkoutRequestId, 'phone' => $phoneProvided, 'mpesa_payment_id' => $mpesaRec->id]);
                                        }
                                    } catch (\Exception $e) {
                                        \Log::error('Error when looking up mpesa_payments for phone during finalize: '.$e->getMessage());
                                    }
                                }

                                if (empty($phoneProvided)) {
                                    DB::rollBack();
                                    $output = ['success' => 0, 'msg' => __('validation.required', ['attribute' => 'phone number']) ?: 'Phone number required for MPESA payments.'];
                                    // Log for diagnostics
                                    \Log::info('SellPosController::store returning (mpesa_phone_missing)', ['output' => $output, 'user_id' => $user_id ?? null]);
                                    if (!$is_direct_sale) {
                                        return $output;
                                    } else {
                                        return redirect()->back()->with('status', $output);
                                    }
                                }

                            // If phone is missing from user input, try to use the phone recorded on the mpesa_payments row
                            $checkoutRequestId = $pl['checkout_request_id'] ?? '';
                            if (empty($phoneProvided) && !empty($checkoutRequestId)) {
                                try {
                                    $mpesaRec = \App\MpesaPayment::where('checkout_request_id', $checkoutRequestId)->first();
                                    if ($mpesaRec && !empty($mpesaRec->phone_number)) {
                                        $phoneProvided = $mpesaRec->phone_number;
                                        \Log::info('SellPosController::store using phone from mpesa_payments', ['checkout_request_id' => $checkoutRequestId, 'phone' => $phoneProvided, 'mpesa_payment_id' => $mpesaRec->id]);
                                    }
                                } catch (\Exception $e) {
                                    \Log::error('Error when looking up mpesa_payments for phone during finalize: '.$e->getMessage());
                                }
                            }

                            if (empty($phoneProvided)) {
                                DB::rollBack();
                                $output = ['success' => 0, 'msg' => __('validation.required', ['attribute' => 'phone number']) ?: 'Phone number required for MPESA payments.'];
                                // Log for diagnostics
                                \Log::info('SellPosController::store returning (mpesa_phone_missing)', ['output' => $output, 'user_id' => $user_id ?? null]);
                                if (!$is_direct_sale) {
                                    return $output;
                                } else {
                                    return redirect()->back()->with('status', $output);
                                }
                            }
                            $mpesa_status = strtolower($pl['mpesa_status'] ?? '');
                            $receipt = $pl['mpesa_receipt_number'] ?? '';
                            $checkoutRequestId = $pl['checkout_request_id'] ?? '';

                            // Server-side verification: DO NOT trust client-supplied "paid" status blindly.
                            // Try to find an MpesaPayment record that unequivocally matches this payment line.
                            $mpesaPayment = null;
                            if (!empty($checkoutRequestId)) {
                                $mpesaPayment = \App\MpesaPayment::where('checkout_request_id', $checkoutRequestId)
                                    ->where('payment_type', 'sell')
                                    ->orderBy('created_at', 'desc')
                                    ->first();
                            }

                            // Fallback: try to find by receipt number if provided
                            if (!$mpesaPayment && !empty($receipt)) {
                                $mpesaPayment = \App\MpesaPayment::where('mpesa_receipt_number', $receipt)
                                    ->where('payment_type', 'sell')
                                    ->first();
                            }

                            if ($mpesaPayment && ($mpesaPayment->business_id != $transaction->business_id
                                || ($mpesaPayment->pos_location_id && $mpesaPayment->pos_location_id != $transaction->location_id))) {
                                DB::rollBack();
                                $output = ['success' => 0, 'msg' => __('payment.pos_mpesa_wrong_branch')];
                                return ! $is_direct_sale ? $output : redirect()->back()->with('status', $output);
                            }
                            if ($mpesaPayment && round((float) $mpesaPayment->amount, 2)
                                !== round((float) $this->transactionUtil->num_uf($pl['amount'] ?? 0), 2)) {
                                DB::rollBack();
                                $output = ['success' => 0, 'msg' => __('payment.c2b_amount_mismatch')];
                                return ! $is_direct_sale ? $output : redirect()->back()->with('status', $output);
                            }
                            $serverConfirmed = false;

                            // A successful STK status query does not include the receipt. Only the
                            // callback's receipt metadata is authoritative for finalization.
                            if ($mpesaPayment && strtolower($mpesaPayment->transaction_status) === 'paid'
                                && ! empty($mpesaPayment->mpesa_receipt_number)) {
                                if (empty($mpesaPayment->consumed_by_transaction_id) || $mpesaPayment->consumed_by_transaction_id == $transaction->id) {
                                    $serverConfirmed = true;
                                } else {
                                    // Already consumed by another transaction — cannot reuse
                                    DB::rollBack();
                                    \Log::warning('MPESA payment already consumed by another transaction during finalize', ['mpesa_payment_id' => $mpesaPayment->id, 'consumed_by' => $mpesaPayment->consumed_by_transaction_id, 'current_transaction' => $transaction->id]);
                                    $output = ['success' => 0, 'msg' => __('payment.mpesa_already_used') ?: 'MPESA payment already used for another transaction.'];
                                    if (!$is_direct_sale) {
                                        return $output;
                                    } else {
                                        return redirect()->back()->with('status', $output);
                                    }
                                }
                            }

                            // If not confirmed yet but we have a checkoutRequestId, perform authoritative query
                            if (!$serverConfirmed && !empty($checkoutRequestId)) {
                                try {
                                    $mpesaCtrl = new \App\Http\Controllers\MpesaController();
                                    $queryResult = $mpesaCtrl->queryMpesaPaymentStatus($checkoutRequestId);
                                    if (!empty($queryResult['success']) && in_array(strtolower($queryResult['transaction_status']), ['success','paid'])) {
                                        // Ensure there's a DB record for this checkout id and it is of type 'sell'
                                        if (!$mpesaPayment) {
                                            $mpesaPayment = \App\MpesaPayment::where('checkout_request_id', $checkoutRequestId)
                                                ->where('payment_type', 'sell')
                                                ->where('business_id', $transaction->business_id)
                                                ->where(function ($query) use ($transaction) {
                                                    $query->whereNull('pos_location_id')->orWhere('pos_location_id', $transaction->location_id);
                                                })
                                                ->first();
                                        }

                                        // If DB record exists, mark it paid and mark consumed for this transaction and trust it. If no DB record exists, do NOT accept a generic query result.
                                        if ($mpesaPayment) {
                                            // If consumed by another transaction, reject
                                            if (!empty($mpesaPayment->consumed_by_transaction_id) && $mpesaPayment->consumed_by_transaction_id != $transaction->id) {
                                                DB::rollBack();
                                                \Log::warning('MPESA authoritative query confirmed but mpesa_payments row already consumed by another transaction', ['checkout_request_id' => $checkoutRequestId, 'mpesa_payment_id' => $mpesaPayment->id, 'consumed_by' => $mpesaPayment->consumed_by_transaction_id]);
                                                $output = ['success' => 0, 'msg' => __('payment.mpesa_already_used') ?: 'MPESA payment already used for another transaction.'];
                                                if (!$is_direct_sale) {
                                                    return $output;
                                                } else {
                                                    return redirect()->back()->with('status', $output);
                                                }
                                            }

                                            $mpesaPayment->update([
                                                'transaction_status' => 'paid',
                                                'paid_at' => \Carbon\Carbon::now(),
                                                'result_code' => $queryResult['result_code'] ?? $mpesaPayment->result_code,
                                                'result_desc' => $queryResult['result_desc'] ?? $mpesaPayment->result_desc,
                                                'consumed_by_transaction_id' => $transaction->id,
                                                'consumed_at' => \Carbon\Carbon::now(),
                                            ]);
                                            $serverConfirmed = true;
                                            \Log::info('MPESA authoritative query confirmed payment during finalize and marked consumed', ['checkout_request_id' => $checkoutRequestId, 'transaction_status' => $queryResult['transaction_status'], 'payment_id' => $mpesaPayment->id, 'consumed_by' => $transaction->id]);
                                        } else {
                                            // We will not accept a query result for a checkout id that isn't represented in mpesa_payments
                                            \Log::warning('MPESA query succeeded but no matching mpesa_payments row found for checkout_request_id during finalize', ['checkout_request_id' => $checkoutRequestId]);
                                        }
                                    }
                                } catch (\Exception $e) {
                                    \Log::error('Error querying MPESA during finalize: ' . $e->getMessage());
                                }
                            }

                            if (!$serverConfirmed) {
                                DB::rollBack();
                                $output = ['success' => 0, 'msg' => __('payment.mpesa_not_confirmed') ?: 'MPESA payment not confirmed. Please wait until payment is received.'];
                                // Log the response for diagnostics
                                \Log::info('SellPosController::store returning (mpesa_not_confirmed)', ['output' => $output, 'checkout_request_id' => $checkoutRequestId ?? null, 'user_id' => $user_id ?? null]);
                                if (!$is_direct_sale) {
                                    return $output;
                                } else {
                                    return redirect()->back()->with('status', $output);
                                }
                            }
                        }
                    }
                }

                //Check for final and do some processing.
                if ($input['status'] == 'final') {
                    if (!$is_direct_sale) {
                        //set service staff timer
                        foreach ($input['products'] as $product_line) {
                            if (!empty($product_line['res_service_staff_id'])) {
                                $product = Product::find($product_line['product_id']);

                                if (!empty($product->preparation_time_in_minutes)) {
                                    $service_staff = User::find($product_line['res_service_staff_id']);

                                    $base_time = \Carbon::parse($transaction->transaction_date);

                                    //if already assigned set base time as available_at
                                    if (!empty($service_staff->available_at) && \Carbon::parse($service_staff->available_at)->gt(\Carbon::now())) {
                                        $base_time = \Carbon::parse($service_staff->available_at);
                                    }

                                    $total_minutes = $product->preparation_time_in_minutes * $this->transactionUtil->num_uf($product_line['quantity']);

                                    $service_staff->available_at = $base_time->addMinutes($total_minutes);
                                    $service_staff->save();
                                }
                            }
                        }
                    }
                    //update product stock
                    foreach ($input['products'] as $key => $product) {
                        if ($bcCheckout !== null) {
                            $decrease_qty = $this->productUtil->bcPhysicalQuantity($product, $bcCheckout['pricingLines'][$key]);
                        } else {
                            $decrease_qty = $this->productUtil
                                ->num_uf($product['quantity']);
                            if (!empty($product['base_unit_multiplier'])) {
                                $decrease_qty = $decrease_qty * $product['base_unit_multiplier'];
                            }
                            $decrease_qty += $this->transactionUtil->calculateBonusQuantityForSellProduct(
                                $product,
                                $this->productUtil->num_uf($product['quantity']),
                                !empty($product['base_unit_multiplier']) ? (float) $product['base_unit_multiplier'] : 1.0
                            );
                        }

                        if ($product['enable_stock']) {
                            $this->productUtil->decreaseProductQuantity(
                                $product['product_id'],
                                $product['variation_id'],
                                $input['location_id'],
                                $decrease_qty
                            );
                        }

                        if ($product['product_type'] == 'combo') {
                            //Decrease quantity of combo as well.
                            $this->productUtil
                                ->decreaseProductQuantityCombo(
                                    $product['combo'],
                                    $input['location_id']
                                );
                        }
                    }

                    //Add payments to Cash Register
                    if (!$is_direct_sale && !$transaction->is_suspend && !empty($input['payment']) && !$is_credit_sale) {
                        $this->cashRegisterUtil->addSellPayments($transaction, $input['payment']);
                    }

                    //Update payment status
                    $payment_status = $this->transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);

                    $transaction->payment_status = $payment_status;

                    if ($request->session()->get('business.enable_rp') == 1) {
                        $redeemed = !empty($input['rp_redeemed']) ? $input['rp_redeemed'] : 0;
                        $this->transactionUtil->updateCustomerRewardPoints($contact_id, $transaction->rp_earned, 0, $redeemed);
                    }

                    //Allocate the quantity from purchase and add mapping of
                    //purchase & sell lines in
                    //transaction_sell_lines_purchase_lines table
                    $business_details = $this->businessUtil->getDetails($business_id);
                    $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);

                    $business = ['id' => $business_id,
                        'accounting_method' => $request->session()->get('business.accounting_method'),
                        'location_id' => $input['location_id'],
                        'pos_settings' => $pos_settings,
                    ];
                    $this->transactionUtil->mapPurchaseSell($business, $transaction->sell_lines, 'purchase');

                    //Auto send notification
                    $whatsapp_link = $this->notificationUtil->autoSendNotification($business_id, 'new_sale', $transaction, $transaction->contact);
                }

                if (!empty($transaction->sales_order_ids)) {
                    $this->transactionUtil->updateSalesOrderStatus($transaction->sales_order_ids);
                }

                $this->moduleUtil->getModuleData('after_sale_saved', ['transaction' => $transaction, 'input' => $input]);

                Media::uploadMedia($business_id, $transaction, $request, 'documents');

                $this->transactionUtil->activityLog($transaction, 'added');

                $businessCentralService = app(BusinessCentralSyncService::class);
                // Live BC posting status for the POS page; the token comes
                // from the finalize request and is polled while it runs.
                BusinessCentralSyncService::$salePostStatusToken = (string) $request->input('bc_status_token', '');
                if (($input['status'] ?? null) === 'final'
                    && ! $transaction->is_suspend
                    && $businessCentralService->requiresSuccessfulSaleSyncFor((int) $business_id)) {
                    try {
                        $businessCentralService->syncSale($transaction);
                        $businessCentralSync = [
                            'integration' => 'business_central',
                            'enabled' => true,
                            'success' => true,
                        ];
                    } catch (\Throwable $e) {
                        $businessCentralError = $e->getMessage();
                        throw new BusinessCentralSaleSyncFailed(
                            $e instanceof BusinessCentralSaleReconciliationRequired
                                ? $businessCentralError
                                : 'Sale was not saved in POS because Business Central rejected it: '.$businessCentralError,
                            0,
                            $e
                        );
                    }
                }

                DB::commit();

                $eventResponses = SellCreatedOrModified::dispatch($transaction);
                foreach ($eventResponses as $eventResponse) {
                    if (is_array($eventResponse)
                        && ($eventResponse['integration'] ?? null) === 'business_central') {
                        $businessCentralSync = $eventResponse;
                        break;
                    }
                }

                if (($input['status'] ?? null) === 'final') {
                    $reconcileResult = $this->sellPostingAuditService->reconcileTransaction($transaction->fresh() ?? $transaction);
                }

                // Transmit invoice to eTIMS if enabled and transaction is final (products only)
                if ($input['status'] == 'final' && \App\Services\EtimsService::shouldTransmit($transaction)) {
                    try {
                        $etimsService = new \App\Services\EtimsService();
                        $etimsResult = $etimsService->transmitInvoice($transaction);

                        if ($etimsResult['success']) {
                            \Log::info('eTIMS invoice transmitted successfully', [
                                'transaction_id' => $transaction->id,
                                'invoice_no' => $transaction->invoice_no
                            ]);
                        } else {
                            \Log::warning('eTIMS invoice transmission failed', [
                                'transaction_id' => $transaction->id,
                                'invoice_no' => $transaction->invoice_no,
                                'error' => $etimsResult['message']
                            ]);
                        }
                    } catch (\Exception $e) {
                        \Log::error('eTIMS transmission exception', [
                            'transaction_id' => $transaction->id,
                            'error' => $e->getMessage()
                        ]);
                    }
                }

                if ($request->input('is_save_and_print') == 1) {
                    if (($businessCentralSync['enabled'] ?? false)
                        && ($businessCentralSync['success'] ?? null) === false) {
                        return redirect()
                            ->action([\App\Http\Controllers\SellController::class, 'index'])
                            ->with('status', [
                                'success' => 1,
                                'toast_type' => 'warning',
                                'integration' => 'business_central',
                                'msg' => $businessCentralSync['message'],
                                'business_central_notice' => $businessCentralSync['notice'] ?? null,
                            ]);
                    }

                    //With BC enabled and the sale synced, stay in POS and print
                    //the BC report through the in-page browser print dialog
                    //instead of opening the public invoice page.
                    $bc_print_url = $this->businessCentralInvoiceUrl((int) $business_id, (int) $transaction->id, true);
                    if (! empty($bc_print_url)) {
                        return redirect()
                            ->action([\App\Http\Controllers\SellController::class, 'index'])
                            ->with('status', $output ?? ['success' => 1, 'msg' => trans('sale.pos_sale_added')])
                            ->with('bc_print_url', $bc_print_url);
                    }

                    $url = $this->transactionUtil->getInvoiceUrl($transaction->id, $business_id);
                    return redirect()->to($url . '?print_on_load=true');
                }

                $msg = trans('sale.pos_sale_added');
                $receipt = '';
                $invoice_layout_id = $request->input('invoice_layout_id');
                $print_invoice = false;
                if (!$is_direct_sale) {
                    if ($input['status'] == 'draft') {
                        $msg = trans('sale.draft_added');

                        if ($input['is_quotation'] == 1) {
                            $msg = trans('lang_v1.quotation_added');
                            $print_invoice = true;
                        }
                    } elseif ($input['status'] == 'final') {
                        $print_invoice = true;
                    }
                }

                if ($transaction->is_suspend == 1 && empty($pos_settings['print_on_suspend'])) {
                    $print_invoice = false;
                }

                if (!auth()->user()->can('print_invoice')) {
                    $print_invoice = false;
                }

                if ($print_invoice) {
                    $receipt = $this->receiptContent(
                        $business_id,
                        $input['location_id'],
                        $transaction->id,
                        null,
                        false,
                        true,
                        $invoice_layout_id,
                        false,
                        null,
                        $input['status'] === 'final'
                    );
                }

                $output = ['success' => 1, 'msg' => $msg, 'receipt' => $receipt];

                if (($businessCentralSync['enabled'] ?? false)
                    && ($businessCentralSync['success'] ?? null) === false) {
                    $output['business_central_sync'] = $businessCentralSync;
                    if ($is_direct_sale) {
                        $output['toast_type'] = 'warning';
                        $output['integration'] = 'business_central';
                        $output['msg'] = $businessCentralSync['message'];
                        $output['business_central_notice'] = $businessCentralSync['notice'] ?? null;
                    }
                }

                if (!empty($whatsapp_link)) {
                    $output['whatsapp_link'] = $whatsapp_link;
                }
                } else {
                    $output = ['success' => 0,
                        'msg' => trans('messages.something_went_wrong'),
                    ];
                    // Log no-products/no-transaction case
                    \Log::info('SellPosController::store returning (no_products)', ['output' => $output, 'user_id' => $user_id ?? null]);
                }
        } catch (\Exception $e) {
            if (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack($transactionLevel);
            }
            \Log::emergency('File:' . $e->getFile() . 'Line:' . $e->getLine() . 'Message:' . $e->getMessage());
            $msg = trans('messages.something_went_wrong');

            if (get_class($e) == \App\Exceptions\PurchaseSellMismatch::class) {
                $msg = $e->getMessage();
            }
            if (get_class($e) == \App\Exceptions\AdvanceBalanceNotAvailable::class) {
                $msg = $e->getMessage();
            }
            if ($e instanceof \Illuminate\Validation\ValidationException) {
                $msg = implode("\n", \Illuminate\Support\Arr::flatten($e->errors()));
            }
            if ($e instanceof BusinessCentralSaleSyncFailed) {
                $msg = $e->getPrevious() instanceof BusinessCentralSaleReconciliationRequired
                    ? $e->getPrevious()->getMessage()
                    : BusinessCentralResponseException::messageForUser($e);
            }

            $output = ['success' => 0,
                'msg' => $msg,
            ];
            if ($e instanceof BusinessCentralSaleSyncFailed) {
                $output['integration'] = 'business_central';
                $output['toast_type'] = 'error';
                $output['business_central_notice'] = $e->getPrevious() instanceof BusinessCentralSaleReconciliationRequired
                    ? 'Sale was not saved in POS; Business Central may have posted it. Reconcile before retrying.'
                    : 'Sale was not saved in POS.';
                $output['bc_submission_held'] = $e->getPrevious() instanceof BusinessCentralSaleReconciliationRequired;
            }
            // Also log the output form we will send to client for easier debugging
            \Log::info('SellPosController::store returning (exception)', ['output' => $output, 'exception_message' => $e->getMessage(), 'user_id' => $user_id ?? null]);
        }

        if (!$is_direct_sale || ($request->expectsJson() && empty($output['success']))) {
            return $output;
        } else {
            if ($input['status'] == 'draft') {
                if (isset($input['is_quotation']) && $input['is_quotation'] == 1) {
                    return redirect()
                        ->action([\App\Http\Controllers\SellController::class, 'getQuotations'])
                        ->with('status', $output);
                } else {
                    return redirect()
                        ->action([\App\Http\Controllers\SellController::class, 'getDrafts'])
                        ->with('status', $output);
                }
            } elseif ($input['status'] == 'quotation') {
                return redirect()
                    ->action([\App\Http\Controllers\SellController::class, 'getQuotations'])
                    ->with('status', $output);
            } elseif (isset($input['type']) && $input['type'] == 'sales_order') {
                return redirect()
                    ->action([\App\Http\Controllers\SalesOrderController::class, 'index'])
                    ->with('status', $output);
            } else {
                if (!empty($input['sub_type']) && $input['sub_type'] == 'repair') {
                    $redirect_url = $input['print_label'] == 1 ? action([\Modules\Repair\Http\Controllers\RepairController::class, 'printLabel'], [$transaction->id]) : action([\Modules\Repair\Http\Controllers\RepairController::class, 'index']);

                    return redirect($redirect_url)
                        ->with('status', $output);
                }

                return redirect()
                    ->action([\App\Http\Controllers\SellController::class, 'index'])
                    ->with('status', $output);
            }
        }
    }

    public function mobileReceiptContent(Transaction $transaction, ?int $paperMm = null): array
    {
        $invoiceLayoutId = $transaction->is_direct_sale ? $transaction->location->sale_invoice_layout_id : null;
        $designOverride = $paperMm === 58 ? 'slim2' : ($paperMm === 80 ? 'slim' : null);

        return $this->receiptContent(
            $transaction->business_id, $transaction->location_id, $transaction->id,
            'browser', false, false, $invoiceLayoutId, false, $designOverride
        );
    }

    /**
     * Returns the content for the receipt
     *
     * @param  int  $business_id
     * @param  int  $location_id
     * @param  int  $transaction_id
     * @param  string  $printer_type = null
     * @return array
     */
    private function receiptContent(
        $business_id,
        $location_id,
        $transaction_id,
        $printer_type = null,
        $is_package_slip = false,
        $from_pos_screen = true,
        $invoice_layout_id = null,
        $is_delivery_note = false,
        $design_override = null,
        $initial_bc_print = false
    ) {
        $output = ['is_enabled' => false,
            'print_type' => 'browser',
            'html_content' => null,
            'printer_config' => [],
            'data' => [],
        ];

        $business_details = $this->businessUtil->getDetails($business_id);
        $location_details = BusinessLocation::find($location_id);

        if ($from_pos_screen && $location_details->print_receipt_on_invoice != 1) {
            return $output;
        }
        //Check if printing of invoice is enabled or not.
        //If enabled, get print type.
        $output['is_enabled'] = true;

        $invoice_layout_id = !empty($invoice_layout_id) ? $invoice_layout_id : $location_details->invoice_layout_id;
        $invoice_layout = $this->businessUtil->invoiceLayout($business_id, $invoice_layout_id);
        if (!empty($design_override)) {
            $invoice_layout->design = $design_override;
        }

        //Check if printer setting is provided.
        $receipt_printer_type = is_null($printer_type) ? $location_details->receipt_printer_type : $printer_type;
        if (str_contains((string) request()->userAgent(), 'BreMac360App/')) {
            $receipt_printer_type = 'browser';
        }

        $receipt_details = $this->transactionUtil->getReceiptDetails($transaction_id, $location_id, $invoice_layout, $business_details, $location_details, $receipt_printer_type);

        $currency_details = [
            'symbol' => $business_details->currency_symbol,
            'thousand_separator' => $business_details->thousand_separator,
            'decimal_separator' => $business_details->decimal_separator,
        ];
        $receipt_details->currency = $currency_details;

        if ($is_package_slip) {
            $output['html_content'] = view('sale_pos.receipts.packing_slip', compact('receipt_details'))->render();

            return $output;
        }

        if ($is_delivery_note) {
            $output['html_content'] = view('sale_pos.receipts.delivery_note', compact('receipt_details'))->render();

            return $output;
        }

        $output['print_title'] = $receipt_details->invoice_no;

        //Prefer the Business Central posted invoice report layout when available.
        if ($receipt_printer_type != 'printer') {
            $bc_invoice_url = $this->businessCentralInvoiceUrl(
                (int) $business_id,
                (int) $transaction_id,
                $initial_bc_print
            );
            if (!empty($bc_invoice_url)) {
                $output['bc_invoice_url'] = $bc_invoice_url;
            }
        }

        //If print type browser - return the content, printer - return printer config data, and invoice format config
        if ($receipt_printer_type == 'printer') {
            $output['print_type'] = 'printer';
            $output['printer_config'] = $this->businessUtil->printerConfig($business_id, $location_details->printer_id);
            $output['data'] = $receipt_details;
        } else {
            $layout = !empty($receipt_details->design) ? 'sale_pos.receipts.' . $receipt_details->design : 'sale_pos.receipts.classic';

            $output['html_content'] = view($layout, compact('receipt_details'))->render();
        }

        return $output;
    }

    /**
     * Returns the secure print URL of the posted Business Central invoice
     * when the integration is enabled and the sale is synced, else null.
     */
    private function businessCentralInvoiceUrl(
        int $business_id,
        int $transaction_id,
        bool $initial_print = false
    ): ?string
    {
        try {
            if (!app(BusinessCentralSyncService::class)->enabledFor($business_id)) {
                return null;
            }

            $has_synced_invoice = BusinessCentralMapping::where('business_id', $business_id)
                ->where('entity_type', 'sale')
                ->where('local_id', $transaction_id)
                ->where('status', 'synced')
                ->whereNotNull('bc_id')
                ->exists();

            if (! $has_synced_invoice) {
                return null;
            }

            if ($initial_print) {
                return URL::temporarySignedRoute(
                    'sell.printBusinessCentralInvoice',
                    now()->addMinutes(15),
                    [
                        'transaction_id' => $transaction_id,
                        'initial_print' => 1,
                        'format' => 'html',
                    ]
                );
            }

            return route('sell.printBusinessCentralInvoice', [
                'transaction_id' => $transaction_id,
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Could not resolve Business Central invoice print URL.', [
                'transaction_id' => $transaction_id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        $business_id = request()->session()->get('user.business_id');
        $transaction = Transaction::where('business_id', $business_id)
            ->where('type', 'sell')
            ->with(['price_group', 'types_of_service'])
            ->findOrFail($id);
        $can_manage_suspended = auth()->user()->canAccessSuspendedSale($transaction);
        if ($transaction->is_suspend && ! $can_manage_suspended) {
            abort(403, 'Unauthorized action.');
        }
        if ($transaction->is_suspend && $transaction->businessCentralSaleMapping()
            ->where('status', 'synced')->exists()) {
            return back()->with('status', ['success' => 0, 'msg' => __('lang_v1.pos_suspended_already_in_bc')]);
        }
        if (! $this->businessUtil->is_admin(auth()->user())
            && $transaction->businessCentralSaleMapping()->where('status', 'synced')->exists()) {
            return back()->with('status', [
                'success' => 0,
                'msg' => __('lang_v1.bc_posted_sale_cashier_locked'),
            ]);
        }

        if (!($can_manage_suspended || auth()->user()->can('superadmin') || auth()->user()->can('sell.update')
            || auth()->user()->can('edit_pos_payment')
            || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') &&
                auth()->user()->can('repair.update')))) {
            abort(403, 'Unauthorized action.');
        }

        if (! $transaction->is_direct_sale && $transaction->usesBusinessCentralPayments()) {
            return back()->with('status', ['success' => 0, 'msg' => 'This POS invoice is managed in Business Central and cannot be edited in POS.']);
        }

        //Check if the transaction can be edited or not.
        $edit_days = request()->session()->get('business.transaction_edit_days');
        if (!$this->transactionUtil->canBeEdited($id, $edit_days)) {
            return back()
                ->with('status', ['success' => 0,
                    'msg' => __('messages.transaction_edit_not_allowed', ['days' => $edit_days])]);
        }

        //Check if there is a open register, if no then redirect to Create Register screen.
        if ($this->cashRegisterUtil->countOpenedRegister() == 0) {
            return redirect()->action([\App\Http\Controllers\CashRegisterController::class, 'create']);
        }

        //Check if return exist then not allowed
        if ($this->transactionUtil->isReturnExist($id)) {
            return back()->with('status', ['success' => 0,
                'msg' => __('lang_v1.return_exist')]);
        }

        $walk_in_customer = $this->contactUtil->getWalkInCustomer($business_id);

        $business_details = $this->businessUtil->getDetails($business_id);

        $taxes = TaxRate::forBusinessDropdown($business_id, true, true);

        $location_id = $transaction->location_id;
        $business_location = BusinessLocation::find($location_id);
        $payment_types = $this->productUtil->payment_types($business_location, true);
        $location_printer_type = $business_location->receipt_printer_type;
        $sell_details = TransactionSellLine::join(
            'products AS p',
            'transaction_sell_lines.product_id',
            '=',
            'p.id'
        )
            ->join(
                'variations AS variations',
                'transaction_sell_lines.variation_id',
                '=',
                'variations.id'
            )
            ->join(
                'product_variations AS pv',
                'variations.product_variation_id',
                '=',
                'pv.id'
            )
            ->leftjoin('variation_location_details AS vld', function ($join) use ($location_id) {
                $join->on('variations.id', '=', 'vld.variation_id')
                    ->where('vld.location_id', '=', $location_id);
            })
            ->leftjoin('units', 'units.id', '=', 'p.unit_id')
            ->leftjoin('units as u', 'p.secondary_unit_id', '=', 'u.id')
            ->where('transaction_sell_lines.transaction_id', $id)
            ->with(['warranties'])
            ->select(
                DB::raw("IF(pv.is_dummy = 0, CONCAT(p.name, ' (', pv.name, ':',variations.name, ')'), p.name) AS product_name"),
                'p.id as product_id',
                'p.enable_stock',
                'p.image as product_image',
                'p.name as product_actual_name',
                'p.type as product_type',
                'pv.name as product_variation_name',
                'pv.is_dummy as is_dummy',
                'variations.name as variation_name',
                'variations.sub_sku',
                'p.barcode_type',
                'p.enable_sr_no',
                'variations.id as variation_id',
                'units.short_name as unit',
                'units.allow_decimal as unit_allow_decimal',
                'u.short_name as second_unit',
                'transaction_sell_lines.secondary_unit_quantity',
                'transaction_sell_lines.tax_id as tax_id',
                'transaction_sell_lines.item_tax as item_tax',
                'transaction_sell_lines.unit_price as default_sell_price',
                'transaction_sell_lines.unit_price_before_discount as unit_price_before_discount',
                'transaction_sell_lines.unit_price_inc_tax as sell_price_inc_tax',
                'transaction_sell_lines.id as transaction_sell_lines_id',
                'transaction_sell_lines.id',
                'transaction_sell_lines.quantity as quantity_ordered',
                'transaction_sell_lines.sell_line_note as sell_line_note',
                'transaction_sell_lines.parent_sell_line_id',
                'transaction_sell_lines.lot_no_line_id',
                'transaction_sell_lines.line_discount_type',
                'transaction_sell_lines.line_discount_amount',
                'transaction_sell_lines.res_service_staff_id',
                'units.id as unit_id',
                'transaction_sell_lines.sub_unit_id',

                //qty_available not added when negative to avoid max quanity getting decreased in edit and showing error in max quantity validation
                DB::raw('IF(vld.qty_available > 0, vld.qty_available + transaction_sell_lines.quantity, transaction_sell_lines.quantity) AS qty_available')
            )
            ->get();
        if (!empty($sell_details)) {
            $bcVatEnabled = \App\Services\BusinessCentralVatService::forCurrentSettings()->enabledFor((int) $business_id);
            foreach ($sell_details as $key => $value) {
                if ($bcVatEnabled) {
                    $value->bc_vat_customer_id = (int) $transaction->contact_id;
                }
                $variation = Variation::with('media')->find($value->variation_id);
                $sell_details[$key]->media = $variation ? $variation->media : collect();

                //If modifier or combo sell line then unset
                if (!empty($sell_details[$key]->parent_sell_line_id)) {
                    unset($sell_details[$key]);
                } else {
                    if ($transaction->status != 'final') {
                        $actual_qty_avlbl = $value->qty_available - $value->quantity_ordered;
                        $sell_details[$key]->qty_available = $actual_qty_avlbl;
                        $value->qty_available = $actual_qty_avlbl;
                    }

                    $sell_details[$key]->formatted_qty_available = $this->productUtil->num_f($value->qty_available, false, null, true);

                    //Add available lot numbers for dropdown to sell lines
                    $lot_numbers = [];
                    if (request()->session()->get('business.enable_lot_number') == 1 || request()->session()->get('business.enable_product_expiry') == 1) {
                        $lot_number_obj = $this->transactionUtil->getLotNumbersFromVariation($value->variation_id, $business_id, $location_id);
                        foreach ($lot_number_obj as $lot_number) {
                            //If lot number is selected added ordered quantity to lot quantity available
                            if ($value->lot_no_line_id == $lot_number->purchase_line_id) {
                                $lot_number->qty_available += $value->quantity_ordered;
                            }

                            $lot_number->qty_formated = $this->productUtil->num_f($lot_number->qty_available);
                            $lot_numbers[] = $lot_number;
                        }
                    }
                    $sell_details[$key]->lot_numbers = $lot_numbers;

                    if (!empty($value->sub_unit_id)) {
                        $value = $this->productUtil->changeSellLineUnit($business_id, $value);
                        $sell_details[$key] = $value;
                    }

                    $sell_details[$key]->formatted_qty_available = $this->productUtil->num_f($value->qty_available, false, null, true);

                    if ($this->transactionUtil->isModuleEnabled('modifiers')) {
                        //Add modifier details to sel line details
                        $sell_line_modifiers = TransactionSellLine::where('parent_sell_line_id', $sell_details[$key]->transaction_sell_lines_id)
                            ->where('children_type', 'modifier')
                            ->get();
                        $modifiers_ids = [];
                        if (count($sell_line_modifiers) > 0) {
                            $sell_details[$key]->modifiers = $sell_line_modifiers;
                            foreach ($sell_line_modifiers as $sell_line_modifier) {
                                $modifiers_ids[] = $sell_line_modifier->variation_id;
                            }
                        }
                        $sell_details[$key]->modifiers_ids = $modifiers_ids;

                        //add product modifier sets for edit
                        $this_product = Product::find($sell_details[$key]->product_id);
                        if (count($this_product->modifier_sets) > 0) {
                            $sell_details[$key]->product_ms = $this_product->modifier_sets;
                        }
                    }

                    //Get details of combo items
                    if ($sell_details[$key]->product_type == 'combo') {
                        $sell_line_combos = TransactionSellLine::where('parent_sell_line_id', $sell_details[$key]->transaction_sell_lines_id)
                            ->where('children_type', 'combo')
                            ->get()
                            ->toArray();
                        if (!empty($sell_line_combos)) {
                            $sell_details[$key]->combo_products = $sell_line_combos;
                        }

                        //calculate quantity available if combo product
                        $combo_variations = [];
                        foreach ($sell_line_combos as $combo_line) {
                            $combo_variations[] = [
                                'variation_id' => $combo_line['variation_id'],
                                'quantity' => $combo_line['quantity'] / $sell_details[$key]->quantity_ordered,
                                'unit_id' => null,
                            ];
                        }
                        $sell_details[$key]->qty_available =
                        $this->productUtil->calculateComboQuantity($location_id, $combo_variations);

                        if ($transaction->status == 'final') {
                            $sell_details[$key]->qty_available = $sell_details[$key]->qty_available + $sell_details[$key]->quantity_ordered;
                        }

                        $sell_details[$key]->formatted_qty_available = $this->productUtil->num_f($sell_details[$key]->qty_available, false, null, true);
                    }
                }
            }
        }

        $featured_products = $business_location->getFeaturedProducts();

        $payment_lines = $this->transactionUtil->getPaymentDetails($id);
        //If no payment lines found then add dummy payment line.
        if (empty($payment_lines)) {
            $payment_lines[] = $this->dummyPaymentLine;
        }

        $shortcuts = json_decode($business_details->keyboard_shortcuts, true);

        $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);
        $pos_card_disabled = !empty($pos_settings['disable_card']);

        $commsn_agnt_setting = $business_details->sales_cmsn_agnt;
        $commission_agent = [];
        if ($commsn_agnt_setting == 'user') {
            $commission_agent = User::forDropdown($business_id, false);
        } elseif ($commsn_agnt_setting == 'cmsn_agnt') {
            $commission_agent = User::saleCommissionAgentsDropdown($business_id, false);
        }

        //If brands, category are enabled then send else false.
        $categories = (request()->session()->get('business.enable_category') == 1) ? Category::catAndSubCategories($business_id) : false;
        $brands = (request()->session()->get('business.enable_brand') == 1) ? Brands::forDropdown($business_id)
            ->prepend(__('lang_v1.all_brands'), 'all') : false;

        $change_return = collect($payment_lines)->firstWhere('is_return', 1)
            ?? array_replace($this->dummyPaymentLine,
                TransactionPayment::resolveChangeReturnDefaults((int) $business_id, $transaction->location_id));

        $types = [];
        if (auth()->user()->can('supplier.create')) {
            $types['supplier'] = __('report.supplier');
        }
        if (auth()->user()->can('customer.create')) {
            $types['customer'] = __('report.customer');
        }
        if (auth()->user()->can('supplier.create') && auth()->user()->can('customer.create')) {
            $types['both'] = __('lang_v1.both_supplier_customer');
        }
        $customer_groups = CustomerGroup::forDropdown($business_id);

        //Accounts
        $accounts = [];
        if ($this->moduleUtil->isModuleEnabled('account')) {
            $accounts = Account::forDropdown($business_id, true, false, true);
        }

        $waiters = [];
        if ($this->productUtil->isModuleEnabled('service_staff') && !empty($pos_settings['inline_service_staff'])) {
            $waiters_enabled = true;
            $waiters = $this->productUtil->serviceStaffDropdown($business_id);
        }
        $redeem_details = [];
        if (request()->session()->get('business.enable_rp') == 1) {
            $redeem_details = $this->transactionUtil->getRewardRedeemDetails($business_id, $transaction->contact_id);

            $redeem_details['points'] += $transaction->rp_redeemed;
            $redeem_details['points'] -= $transaction->rp_earned;
        }

        $edit_discount = auth()->user()->can('edit_product_discount_from_pos_screen');
        $edit_price = auth()->user()->can('edit_product_price_from_pos_screen');
        $shipping_statuses = $this->transactionUtil->shipping_statuses();

        $warranties = $this->__getwarranties();
        $sub_type = request()->get('sub_type');

        //pos screen view from module
        $pos_module_data = $this->moduleUtil->getModuleData('get_pos_screen_view', ['sub_type' => $sub_type]);

        $invoice_schemes = [];
        $default_invoice_schemes = null;

        if ($transaction->status == 'draft') {
            $invoice_schemes = InvoiceScheme::forDropdown($business_id);
            $default_invoice_schemes = InvoiceScheme::getDefault($business_id);
        }

        $invoice_layouts = InvoiceLayout::forDropdown($business_id);

        $customer_due = $this->transactionUtil->getContactDue($transaction->contact_id, $transaction->business_id);

        $customer_due = $customer_due != 0 ? $this->transactionUtil->num_f($customer_due, true) : '';

        //Added check because $users is of no use if enable_contact_assign if false
        $users = config('constants.enable_contact_assign') ? User::forDropdown($business_id, false, false, false, true) : [];
        $only_payment = request()->segment(2) == 'payment';
        $bcService = app(BusinessCentralSyncService::class);
        $bc_edit_location_code = $bcService->routesCustomerLocationsFor((int) $business_id)
            ? ($transaction->bc_sale_location_code ?: $bcService->mappedSaleLocationCode((int) $business_id, (int) $transaction->location_id) ?: '')
            : null;

        return view('sale_pos.edit')
            ->with(compact('business_details', 'taxes', 'payment_types', 'walk_in_customer',
                'sell_details', 'transaction', 'payment_lines', 'location_printer_type', 'shortcuts',
                'commission_agent', 'categories', 'pos_settings', 'pos_card_disabled', 'change_return', 'types', 'customer_groups',
                'brands', 'accounts', 'waiters', 'redeem_details', 'edit_price', 'edit_discount',
                'shipping_statuses', 'warranties', 'sub_type', 'pos_module_data', 'invoice_schemes',
                'default_invoice_schemes', 'invoice_layouts', 'featured_products', 'customer_due',
                'users', 'only_payment', 'bc_edit_location_code'));
    }

    /**
     * Update the specified resource in storage.
     * TODO: Add edit log.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        $businessId = (int) $request->session()->get('user.business_id');
        $userId = (int) $request->session()->get('user.id');
        $original = Transaction::where('business_id', $businessId)->findOrFail($id);
        $pricingCheckout = AdminSetting::first();
        $guardedDraft = $pricingCheckout
            && $pricingCheckout->business_central_pricing_checkout_enabled
            && (int) $pricingCheckout->business_central_business_id === $businessId
            && $original->type === 'sell'
            && $original->status === 'draft';
        $guarded = BusinessCentralSaleSubmission::available()
            && app(BusinessCentralSyncService::class)->enabledFor($businessId)
            && ($original->is_suspend || $guardedDraft)
            && ! $request->boolean('is_suspend')
            && $request->input('status') === 'final';
        if (! $guarded) {
            return $this->directSaleResult($request, $this->updateSale($request, $id));
        }
        if ($original->is_suspend && ! auth()->user()->canAccessSuspendedSale($original)) {
            abort(403, 'Unauthorized action.');
        }
        if (! $original->is_suspend
            && ! $this->userHasAnyPermission(auth()->user(), ['sell.update', 'direct_sell.access', 'so.update'])) {
            abort(403, 'Unauthorized action.');
        }

        $postingKey = BusinessCentralSaleSubmission::existingSaleKey($businessId, (int) $id);
        $submission = BusinessCentralSaleSubmission::acquire($postingKey, $businessId, $userId, true);
        if ($submission === null) {
            $outcome = BusinessCentralSaleSubmission::duplicateOutcome($postingKey, $businessId, $userId, true);
            return $this->submissionFailure(
                $request,
                $outcome['message'],
                $outcome['completed'],
                (bool) $original->is_direct_sale,
                $outcome['held']
            );
        }
        $request->attributes->set('bc_posting_key', $postingKey);
        try {
            $submission->saveRecoverySnapshot(array_replace($request->all() + [
                'location_id' => $original->location_id,
                'contact_id' => $original->contact_id,
            ], [
                'invoice_no' => $original->invoice_no,
            ]), $original->is_suspend ? 'suspended_sale' : 'draft_sale');
            return $this->directSaleResult($request, $this->updateSale($request, $id));
        } finally {
            $submission->finish();
        }
    }

    private function updateSale(Request $request, $id)
    {
        $bcCheckout = null;
        $transactionLevel = DB::transactionLevel();
        $original = Transaction::where('business_id', $request->session()->get('user.business_id'))
            ->findOrFail($id);
        $can_manage_suspended = auth()->user()->canAccessSuspendedSale($original);
        if ($original->is_suspend && ! $can_manage_suspended) {
            abort(403, 'Unauthorized action.');
        }
        if ($original->is_suspend && $original->businessCentralSaleMapping()
            ->where('status', 'synced')->exists()) {
            return ['success' => 0, 'msg' => __('lang_v1.pos_suspended_already_in_bc')];
        }
        if (! $this->businessUtil->is_admin(auth()->user())
            && $original->businessCentralSaleMapping()->where('status', 'synced')->exists()) {
            return ['success' => 0, 'msg' => __('lang_v1.bc_posted_sale_cashier_locked')];
        }
        if (!$can_manage_suspended && !auth()->user()->can('sell.update') && !auth()->user()->can('direct_sell.access') &&
            !auth()->user()->can('so.update') && !auth()->user()->can('edit_pos_payment')) {
            abort(403, 'Unauthorized action.');
        }

        if (! $original->is_direct_sale && $original->usesBusinessCentralPayments()) {
            return ['success' => 0, 'msg' => 'This POS invoice is managed in Business Central and cannot be edited in POS.'];
        }

        try {
            $input = $request->except('_token');
            $input['customer_kra_pin'] = $this->validatedCustomerKraPin($request, (int) $original->business_id);
            if ($original->type === 'sell') {
                unset($input['invoice_no']);
            }

            $input['is_credit_sale'] = $request->boolean('is_credit_sale') ? 1 : 0;
            //status is send as quotation from edit sales screen.
            $input['is_quotation'] = 0;
            if ($input['status'] == 'quotation') {
                $input['status'] = 'draft';
                $input['is_quotation'] = 1;
                $input['sub_status'] = 'quotation';
            } elseif ($input['status'] == 'proforma') {
                $input['status'] = 'draft';
                $input['sub_status'] = 'proforma';
                $input['is_quotation'] = 0;
            } else {
                $input['sub_status'] = null;
                $input['is_quotation'] = 0;
            }

            $is_direct_sale = false;
            if (!empty($input['products'])) {
                //Get transaction value before updating.
                $transaction_before = Transaction::find($id);
                $status_before = $transaction_before->status;
                $rp_earned_before = $transaction_before->rp_earned;
                $rp_redeemed_before = $transaction_before->rp_redeemed;

                if ($transaction_before->is_direct_sale == 1) {
                    $is_direct_sale = true;
                }

                $sales_order_ids = $transaction_before->sales_order_ids ?? [];

                //Add change return
                $change_return = $this->prepareChangeReturn(
                    $input, (int) $transaction_before->business_id,
                    $input['location_id'] ?? $transaction_before->location_id, ! $is_direct_sale
                );

                //Check Customer credit limit
                $is_credit_limit_exeeded = $transaction_before->type == 'sell' ? $this->transactionUtil->isCustomerCreditLimitExeeded($input, $id) : false;

                if ($is_credit_limit_exeeded !== false) {
                    $credit_limit_amount = $this->transactionUtil->num_f($is_credit_limit_exeeded, true);
                    $output = ['success' => 0,
                        'msg' => __('lang_v1.cutomer_credit_limit_exeeded', ['credit_limit' => $credit_limit_amount]),
                    ];
                    if (!$is_direct_sale) {
                        return $output;
                    } else {
                        return redirect()
                            ->action([\App\Http\Controllers\SellController::class, 'index'])
                            ->with('status', $output);
                    }
                }

                //Check if there is a open register, if no then redirect to Create Register screen.
                if (!$is_direct_sale && $this->cashRegisterUtil->countOpenedRegister() == 0) {
                    return redirect()->action([\App\Http\Controllers\CashRegisterController::class, 'create']);
                }

                $business_id = $request->session()->get('user.business_id');
                $user_id = $request->session()->get('user.id');
                if (! BusinessLocation::where('business_id', $business_id)->active()->whereKey($input['location_id'] ?? null)->exists()
                    || ! User::can_access_this_location($input['location_id'] ?? null, $business_id)
                    || ! User::can_access_this_location($transaction_before->location_id, $business_id)) {
                    $output = ['success' => 0, 'msg' => __('lang_v1.no_location_access_found')];

                    return $is_direct_sale ? redirect()->back()->with('status', $output) : $output;
                }
                $commsn_agnt_setting = $request->session()->get('business.sales_cmsn_agnt');
                $bcService = app(BusinessCentralSyncService::class);
                $bcRouting = $bcService->routesCustomerLocationsFor((int) $business_id);
                $bcInvoicePayments = $transaction_before->usesBusinessCentralPayments();
                if ($status_before !== 'final' && ($bcRouting || ! empty($transaction_before->bc_sale_location_code))) {
                    $locationId = (int) ($input['location_id'] ?? 0);
                    $locationError = $locationId !== (int) $transaction_before->location_id
                        ? 'Changing a draft’s branch requires creating the sale again so its items use the correct stock.'
                        : ($bcRouting ? $bcService->saleLocationError(
                            (int) $business_id,
                            (int) ($input['contact_id'] ?? 0),
                            $locationId,
                            auth()->user()->permitted_locations(),
                            (string) ($input['bc_routing_location_code'] ?? '')
                        ) : null);
                    if ($locationError !== null) {
                        $output = ['success' => 0, 'msg' => $locationError, 'integration' => 'business_central', 'toast_type' => 'error'];

                        return $is_direct_sale ? redirect()->back()->with('status', $output) : $output;
                    }
                }

                if ($original->type === 'sell') {
                    $bcCheckout = $this->bcCheckoutQuote($request, $input, (int) $business_id, $is_direct_sale, $original);
                }
                $discount = ['discount_type' => $input['discount_type'],
                    'discount_amount' => $input['discount_amount'],
                ];
                $bc_invoice_total = \App\Services\BusinessCentralVatService::forCurrentSettings()->validateSaleInput((int) $business_id, $input);
                $this->validateBcCheckoutVat($bcCheckout, $input['products']);
                $invoice_total = $bc_invoice_total ?? $this->productUtil->calculateInvoiceTotal($input['products'], $input['tax_rate_id'], $discount);

                if (!empty($request->input('transaction_date'))) {
                    $input['transaction_date'] = $this->productUtil->uf_date($request->input('transaction_date'), true);
                }

                $input['commission_agent'] = !empty($request->input('commission_agent')) ? $request->input('commission_agent') : null;
                if ($commsn_agnt_setting == 'logged_in_user') {
                    $input['commission_agent'] = $user_id;
                }

                if (isset($input['exchange_rate']) && $this->transactionUtil->num_uf($input['exchange_rate']) == 0) {
                    $input['exchange_rate'] = 1;
                }

                //Customer group details
                $contact_id = $request->get('contact_id', null);
                $cg = $this->contactUtil->getCustomerGroup($business_id, $contact_id);
                $input['customer_group_id'] = (empty($cg) || empty($cg->id)) ? null : $cg->id;

                //set selling price group id
                $price_group_id = $request->has('price_group') ? $request->input('price_group') : null;

                $input['is_suspend'] = isset($input['is_suspend']) && 1 == $input['is_suspend'] ? 1 : 0;
                if ($input['is_suspend']) {
                    $input['sale_note'] = !empty($input['additional_notes']) ? $input['additional_notes'] : null;
                }

                if ($status_before == 'draft' && !empty($request->input('invoice_scheme_id'))) {
                    $input['invoice_scheme_id'] = $request->input('invoice_scheme_id');
                }

                //Types of service
                if ($this->moduleUtil->isModuleEnabled('types_of_service')) {
                    $input['types_of_service_id'] = $request->input('types_of_service_id');
                    $price_group_id = !empty($request->input('types_of_service_price_group')) ? $request->input('types_of_service_price_group') : $price_group_id;
                    $input['packing_charge'] = !empty($request->input('packing_charge')) ?
                    $this->transactionUtil->num_uf($request->input('packing_charge')) : 0;
                    $input['packing_charge_type'] = $request->input('packing_charge_type');
                    $input['service_custom_field_1'] = !empty($request->input('service_custom_field_1')) ?
                    $request->input('service_custom_field_1') : null;
                    $input['service_custom_field_2'] = !empty($request->input('service_custom_field_2')) ?
                    $request->input('service_custom_field_2') : null;
                    $input['service_custom_field_3'] = !empty($request->input('service_custom_field_3')) ?
                    $request->input('service_custom_field_3') : null;
                    $input['service_custom_field_4'] = !empty($request->input('service_custom_field_4')) ?
                    $request->input('service_custom_field_4') : null;
                    $input['service_custom_field_5'] = !empty($request->input('service_custom_field_5')) ?
                    $request->input('service_custom_field_5') : null;
                    $input['service_custom_field_6'] = !empty($request->input('service_custom_field_6')) ?
                    $request->input('service_custom_field_6') : null;
                }

                $input['selling_price_group_id'] = $price_group_id;

                if ($this->transactionUtil->isModuleEnabled('tables')) {
                    $input['res_table_id'] = request()->get('res_table_id');
                }
                if ($this->transactionUtil->isModuleEnabled('service_staff')) {
                    $input['res_waiter_id'] = request()->get('res_waiter_id');
                }

                if ($this->transactionUtil->isModuleEnabled('kitchen')) {
                    $input['is_kitchen_order'] = request()->get('is_kitchen_order');
                }

                //upload document
                $document_name = $this->transactionUtil->uploadFile($request, 'sell_document', 'documents');
                if (!empty($document_name)) {
                    $input['document'] = $document_name;
                }

                if ($request->input('additional_expense_value_1') != '') {
                    $input['additional_expense_key_1'] = $request->input('additional_expense_key_1');
                    $input['additional_expense_value_1'] = $request->input('additional_expense_value_1');
                }

                if ($request->input('additional_expense_value_2') != '') {
                    $input['additional_expense_key_2'] = $request->input('additional_expense_key_2');
                    $input['additional_expense_value_2'] = $request->input('additional_expense_value_2');
                }

                if ($request->input('additional_expense_value_3') != '') {
                    $input['additional_expense_key_3'] = $request->input('additional_expense_key_3');
                    $input['additional_expense_value_3'] = $request->input('additional_expense_value_3');
                }

                if ($request->input('additional_expense_value_4') != '') {
                    $input['additional_expense_key_4'] = $request->input('additional_expense_key_4');
                    $input['additional_expense_value_4'] = $request->input('additional_expense_value_4');
                }
                $only_payment = !$is_direct_sale && !$can_manage_suspended && !auth()->user()->can('sell.update') && auth()->user()->can('edit_pos_payment');

                if (DB::transactionLevel() === 0 && $transaction_before->type === 'sell' && $input['status'] === 'final') {
                    $this->transactionUtil->ensureSellPaymentReferenceCount($business_id);
                }

                //if edit pos not allowed and only edit payment allowed
                if ($only_payment) {
                    DB::beginTransaction();
                    $this->onlyUpdatePayment($transaction_before, $input);
                    DB::commit();

                    $can_print_invoice = auth()->user()->can('print_invoice');
                    $invoice_layout_id = $request->input('invoice_layout_id');

                    $receipt = $this->receiptContent($business_id, $input['location_id'], $transaction_before->id, null, false, true, $invoice_layout_id);
                    $msg = trans('purchase.payment_updated_success');

                    $output = ['success' => 1, 'msg' => $msg, 'receipt' => $receipt];

                    return $output;
                }

                $reservedInvoice = false;
                $submission = BusinessCentralSaleSubmission::current();
                if ($submission && $status_before !== 'final' && $input['status'] === 'final') {
                    $input['invoice_no'] = $this->transactionUtil->reserveFinalInvoiceNumber(
                        $business_id, $transaction_before->location_id, $input['invoice_scheme_id'] ?? null
                    );
                    $submission->saveRecoverySnapshot(array_replace($request->all(), [
                        'invoice_no' => $input['invoice_no'],
                        'location_id' => $transaction_before->location_id,
                    ]), $transaction_before->is_suspend ? 'suspended_sale' : 'draft_sale');
                    $reservedInvoice = true;
                }

                //Begin transaction
                DB::beginTransaction();

                $usedApprovalTokens = [];
                if (! $is_direct_sale && $transaction_before->type === 'sell') {
                    $existingLines = $transaction_before->sell_lines()
                        ->whereNull('parent_sell_line_id')->lockForUpdate()->get();
                    $existingLineIds = $existingLines->pluck('id')->map(fn ($id) => (int) $id)->all();
                    $submittedLineIds = collect($input['products'])
                        ->pluck('transaction_sell_lines_id')->filter()->map(fn ($id) => (int) $id)->all();
                    if (count($submittedLineIds) !== count(array_unique($submittedLineIds))
                        || array_diff($submittedLineIds, $existingLineIds)) {
                        DB::rollBack();

                        return ['success' => 0, 'msg' => __('lang_v1.pos_supervisor_required')];
                    }
                    foreach ($transaction_before->business->requiresPosSupervisor() ? array_diff($existingLineIds, $submittedLineIds) : [] as $lineId) {
                        $token = $request->input('pos_line_approvals.'.$lineId);
                        $approval = is_string($token) ? $request->session()->get('pos_line_approvals.'.$token) : null;
                        if (! is_array($approval)
                            || ($approval['cashier_id'] ?? null) != $user_id
                            || ($approval['sale_id'] ?? null) != $transaction_before->id
                            || ($approval['action'] ?? null) !== 'remove_line'
                            || ($approval['line_id'] ?? null) != $lineId
                            || ($approval['expires_at'] ?? 0) < now()->timestamp) {
                            DB::rollBack();

                            return ['success' => 0, 'msg' => __('lang_v1.pos_supervisor_required')];
                        }
                        $usedApprovalTokens[] = $token;
                    }
                    if ($transaction_before->business->requiresPosSupervisor()) {
                        foreach ($input['products'] as $product) {
                            if (empty($product['transaction_sell_lines_id'])) {
                                continue;
                            }
                            $line = $existingLines->firstWhere('id', $product['transaction_sell_lines_id']);
                            if ((int) $line->product_id !== (int) ($product['product_id'] ?? 0)) {
                                DB::rollBack();

                                return ['success' => 0, 'msg' => __('lang_v1.pos_supervisor_required')];
                            }
                            $multiplier = 1;
                            if (! empty($product['sub_unit_id'])
                                && ($product['sub_unit_id'] != ($product['product_unit_id'] ?? null))) {
                                $multiplier = $this->transactionUtil->getProductUnitMultiplier(
                                    $business_id, $product['product_id'], $product['sub_unit_id'], $product['product_unit_id'] ?? null
                                );
                            } elseif (! empty($product['base_unit_multiplier'])) {
                                $multiplier = $product['base_unit_multiplier'];
                            }
                            $newQuantity = round($this->transactionUtil->num_uf($product['quantity'] ?? 0) * (float) $multiplier, 4);
                            if ($newQuantity >= round((float) $line->quantity, 4)) {
                                continue;
                            }
                            $lineId = (int) $line->id;
                            $token = $request->input('pos_quantity_approvals.'.$lineId);
                            $approval = is_string($token) ? $request->session()->get('pos_line_approvals.'.$token) : null;
                            if (! is_array($approval)
                                || ($approval['cashier_id'] ?? null) != $user_id
                                || ($approval['sale_id'] ?? null) != $transaction_before->id
                                || ($approval['action'] ?? null) !== 'reduce_quantity'
                                || ($approval['line_id'] ?? null) != $lineId
                                || ($approval['expires_at'] ?? 0) < now()->timestamp
                                || ! is_numeric($approval['minimum_base_quantity'] ?? null)
                                || $newQuantity < round((float) $approval['minimum_base_quantity'], 4)) {
                                DB::rollBack();

                                return ['success' => 0, 'msg' => __('lang_v1.pos_supervisor_required')];
                            }
                            $usedApprovalTokens[] = $token;
                        }
                    }
                }

                $transaction = $this->transactionUtil->updateSellTransaction($id, $business_id, $input, $invoice_total, $user_id, true, ! $reservedInvoice);
                if ($request->attributes->has('bc_posting_key')) {
                    $transaction->bc_posting_key = $request->attributes->get('bc_posting_key');
                    $transaction->save();
                }
                if ($status_before !== 'final' && $bcRouting) {
                    $transaction->bc_sale_location_code = $bcService->mappedSaleLocationCode((int) $business_id, (int) $input['location_id']);
                    if (empty($transaction->bc_sale_location_code)
                        || strcasecmp($transaction->bc_sale_location_code, (string) ($input['bc_routing_location_code'] ?? '')) !== 0) {
                        throw new BusinessCentralSaleSyncFailed('The sale location mapping changed while the sale was being saved. Please reload and try again.');
                    }
                    $transaction->save();
                }

                //update service staff timer
                if (!$is_direct_sale && $transaction->status == 'final') {
                    foreach ($input['products'] as $product_line) {
                        if (!empty($product_line['res_service_staff_id'])) {
                            $product = Product::find($product_line['product_id']);

                            if (!empty($product->preparation_time_in_minutes)) {
                                //if quantity not increase skip line
                                $quantity = $this->transactionUtil->num_uf($product_line['quantity']);
                                if (!empty($product_line['transaction_sell_lines_id'])) {
                                    $sl = TransactionSellLine::find($product_line['transaction_sell_lines_id']);

                                    if ($sl->quantity >= $quantity && $sl->res_service_staff_id == $product_line['res_service_staff_id']) {
                                        continue;
                                    }

                                    //if same service staff assigned quantity is only increased quantity
                                    if ($sl->res_service_staff_id == $product_line['res_service_staff_id']) {
                                        $quantity = $quantity - $sl->quantity;
                                    }
                                }

                                $service_staff = User::find($product_line['res_service_staff_id']);

                                $base_time = \Carbon::parse($transaction->transaction_date);
                                //is transaction date is past take base time as now
                                if ($base_time->lt(\Carbon::now())) {
                                    $base_time = \Carbon::now();
                                }

                                //if already assigned set base time as available_at
                                if (!empty($service_staff->available_at) && \Carbon::parse($service_staff->available_at)->gt(\Carbon::now())) {
                                    $base_time = \Carbon::parse($service_staff->available_at);
                                }

                                $total_minutes = $product->preparation_time_in_minutes * $quantity;

                                $service_staff->available_at = $base_time->addMinutes($total_minutes);
                                $service_staff->save();
                            }
                        }
                    }
                }

                //Update Sell lines
                $deleted_lines = $this->transactionUtil->createOrUpdateSellLines($transaction, $input['products'], $input['location_id'], true, $status_before, [
                    'bc_line_net_amount' => 'bc_line_net_amount', 'bc_line_vat_amount' => 'bc_line_vat_amount', 'bc_line_total' => 'bc_line_total',
                    'bc_line_discount_amount' => 'bc_line_discount_amount',
                ], true, $bcCheckout['pricingLines'] ?? null);

                //Update update lines
                $is_credit_sale = isset($input['is_credit_sale']) && $input['is_credit_sale'] == 1 ? true : false;
                if ($is_credit_sale) {
                    app(\App\Services\PosCashCheckout::class)->validateCreditSale($transaction, [], true);
                }

                $new_sales_order_ids = $transaction->sales_order_ids ?? [];
                $sales_order_ids = array_unique(array_merge($sales_order_ids, $new_sales_order_ids));

                if (!empty($sales_order_ids)) {
                    $this->transactionUtil->updateSalesOrderStatus($sales_order_ids);
                }

                if (!$bcInvoicePayments && !$transaction->is_suspend && !$is_credit_sale) {
                    if (!$is_direct_sale && ($input['status'] ?? '') === 'final') {
                        $cashChange = app(\App\Services\PosCashCheckout::class)->change(
                            $input['payment'] ?? [], (float) $transaction->final_total, $change_return['method'] ?? '',
                            app(BusinessCentralSyncService::class)->retainsManualMpesaExcessFor((int) $business_id)
                        );
                        if ($cashChange !== null) {
                            $input['change_return'] = $cashChange;
                        }
                    }
                    //Add change return
                    $change_return['amount'] = $input['change_return'] ?? 0;
                    $change_return['is_return'] = 1;
                    if (!empty($input['change_return_id'])) {
                        $change_return['payment_id'] = $input['change_return_id'];
                    }
                    $input['payment'][] = $change_return;

                    if (!$is_direct_sale || auth()->user()->can('sell.payments')) {
                        $this->transactionUtil->createOrUpdatePaymentLines($transaction, $input['payment']);

                        //Update cash register
                        if (!$is_direct_sale) {
                            $this->cashRegisterUtil->updateSellPayments($status_before, $transaction, $input['payment']);
                        }
                    }

                    // Server-side safeguard: if sale is being finalized, ensure balance is zero and any MPESA payments are confirmed
                    if (isset($input['status']) && $input['status'] == 'final') {
                        $totalPaid = 0;
                        foreach ($input['payment'] as $pl) {
                            if (isset($pl['is_return']) && $pl['is_return'] == 1) {
                                continue;
                            }
                            $amt = isset($pl['amount']) ? $this->transactionUtil->num_uf($pl['amount']) : 0;
                            $totalPaid += $amt;
                        }

                        $balance = round((float) $transaction->final_total - $totalPaid, 8);
                        if ($balance > 0) {
                            DB::rollBack();
                            $bal_text = $this->transactionUtil->num_f($balance, true);
                            $output = ['success' => 0, 'msg' => __('sale.finalize_balance_not_zero') ?: 'Cannot finalize sale: balance is not zero'];
                            $output['msg'] .= ' (Balance due: ' . $bal_text . ')';
                            return $output;
                        }

                        foreach ($input['payment'] as $pl) {
                            if (isset($pl['method']) && $pl['method'] === 'mpesa') {
                                $phoneProvided = !empty($pl['mpesa_phone'])
                                    ? $pl['mpesa_phone']
                                    : (!empty($pl['phone_number']) ? $pl['phone_number'] : ($request->input('contact_phone') ?? null));

                                if (empty($phoneProvided) && !empty($pl['checkout_request_id'])) {
                                    try {
                                        $mpesaRec = \App\MpesaPayment::where('checkout_request_id', $pl['checkout_request_id'])->first();
                                        if ($mpesaRec && !empty($mpesaRec->phone_number)) {
                                            $phoneProvided = $mpesaRec->phone_number;
                                            \Log::info('SellPosController::update using phone from mpesa_payments', ['checkout_request_id' => $pl['checkout_request_id'], 'phone' => $phoneProvided, 'mpesa_payment_id' => $mpesaRec->id]);
                                        }
                                    } catch (\Exception $e) {
                                        \Log::error('Error when looking up mpesa_payments for phone during finalize (update): '.$e->getMessage());
                                    }
                                }

                                if (empty($phoneProvided)) {
                                    DB::rollBack();
                                    $output = ['success' => 0, 'msg' => __('validation.required', ['attribute' => 'phone number']) ?: 'Phone number required for MPESA payments.'];
                                    \Log::info('SellPosController::update returning (mpesa_phone_missing)', ['output' => $output, 'user_id' => $user_id ?? null]);
                                    return $output;
                                }

                                $mpesa_status = strtolower($pl['mpesa_status'] ?? '');
                                $receipt = $pl['mpesa_receipt_number'] ?? '';
                                $checkoutRequestId = $pl['checkout_request_id'] ?? '';

                                // Server-side verification: DO NOT trust client-supplied "paid" status blindly.
                                // Try to find an MpesaPayment record that unequivocally matches this payment line.
                                $mpesaPayment = null;
                                if (!empty($checkoutRequestId)) {
                                    $mpesaPayment = \App\MpesaPayment::where('checkout_request_id', $checkoutRequestId)
                                        ->where('payment_type', 'sell')
                                        ->orderBy('created_at', 'desc')
                                        ->first();
                                }

                                // Fallback: try to find by receipt number if provided
                                if (!$mpesaPayment && !empty($receipt)) {
                                    $mpesaPayment = \App\MpesaPayment::where('mpesa_receipt_number', $receipt)
                                        ->where('payment_type', 'sell')
                                        ->first();
                                }

                                if ($mpesaPayment && ($mpesaPayment->business_id != $transaction->business_id
                                    || ($mpesaPayment->pos_location_id && $mpesaPayment->pos_location_id != $transaction->location_id))) {
                                    DB::rollBack();
                                    $output = ['success' => 0, 'msg' => __('payment.pos_mpesa_wrong_branch')];
                                    return ! $is_direct_sale ? $output : redirect()->back()->with('status', $output);
                                }
                                if ($mpesaPayment && round((float) $mpesaPayment->amount, 2)
                                    !== round((float) $this->transactionUtil->num_uf($pl['amount'] ?? 0), 2)) {
                                    DB::rollBack();
                                    $output = ['success' => 0, 'msg' => __('payment.c2b_amount_mismatch')];
                                    return ! $is_direct_sale ? $output : redirect()->back()->with('status', $output);
                                }
                                $serverConfirmed = false;

                                // Require callback receipt metadata before treating an STK payment as paid.
                                if ($mpesaPayment && strtolower($mpesaPayment->transaction_status) === 'paid'
                                    && ! empty($mpesaPayment->mpesa_receipt_number)) {
                                    if (empty($mpesaPayment->consumed_by_transaction_id) || $mpesaPayment->consumed_by_transaction_id == $transaction->id) {
                                        $serverConfirmed = true;
                                    } else {
                                        // Already consumed by another transaction — cannot reuse
                                        DB::rollBack();
                                        \Log::warning('MPESA payment already consumed by another transaction during finalize (update)', ['mpesa_payment_id' => $mpesaPayment->id, 'consumed_by' => $mpesaPayment->consumed_by_transaction_id, 'current_transaction' => $transaction->id]);
                                        $output = ['success' => 0, 'msg' => __('payment.mpesa_already_used') ?: 'MPESA payment already used for another transaction.'];
                                        return $output;
                                    }
                                }

                                // If not confirmed yet but we have a checkoutRequestId, perform authoritative query
                                if (!$serverConfirmed && !empty($checkoutRequestId)) {
                                    try {
                                        $mpesaCtrl = new \App\Http\Controllers\MpesaController();
                                        $queryResult = $mpesaCtrl->queryMpesaPaymentStatus($checkoutRequestId);
                                        if (!empty($queryResult['success']) && in_array(strtolower($queryResult['transaction_status']), ['success','paid'])) {
                                            // Ensure there's a DB record for this checkout id and it is of type 'sell'
                                            if (!$mpesaPayment) {
                                                $mpesaPayment = \App\MpesaPayment::where('checkout_request_id', $checkoutRequestId)
                                                    ->where('payment_type', 'sell')
                                                    ->where('business_id', $transaction->business_id)
                                                    ->where(function ($query) use ($transaction) {
                                                        $query->whereNull('pos_location_id')->orWhere('pos_location_id', $transaction->location_id);
                                                    })
                                                    ->first();
                                            }

                                            // If DB record exists, mark it paid and mark consumed for this transaction and trust it. If no DB record exists, do NOT accept a generic query result.
                                            if ($mpesaPayment) {
                                                if (!empty($mpesaPayment->consumed_by_transaction_id) && $mpesaPayment->consumed_by_transaction_id != $transaction->id) {
                                                    DB::rollBack();
                                                    \Log::warning('MPESA authoritative query confirmed but mpesa_payments row already consumed by another transaction (update)', ['checkout_request_id' => $checkoutRequestId, 'mpesa_payment_id' => $mpesaPayment->id, 'consumed_by' => $mpesaPayment->consumed_by_transaction_id]);
                                                    $output = ['success' => 0, 'msg' => __('payment.mpesa_already_used') ?: 'MPESA payment already used for another transaction.'];
                                                    return $output;
                                                }

                                                $mpesaPayment->update([
                                                    'transaction_status' => 'paid',
                                                    'paid_at' => \Carbon\Carbon::now(),
                                                    'result_code' => $queryResult['result_code'] ?? $mpesaPayment->result_code,
                                                    'result_desc' => $queryResult['result_desc'] ?? $mpesaPayment->result_desc,
                                                    'consumed_by_transaction_id' => $transaction->id,
                                                    'consumed_at' => \Carbon\Carbon::now(),
                                                ]);
                                                $serverConfirmed = true;
                                                \Log::info('MPESA authoritative query confirmed payment during finalize (update) and marked consumed', ['checkout_request_id' => $checkoutRequestId, 'transaction_status' => $queryResult['transaction_status'], 'payment_id' => $mpesaPayment->id, 'consumed_by' => $transaction->id]);
                                            } else {
                                                // We will not accept a query result for a checkout id that isn't represented in mpesa_payments
                                                \Log::warning('MPESA query succeeded but no matching mpesa_payments row found for checkout_request_id during finalize', ['checkout_request_id' => $checkoutRequestId]);
                                            }
                                        }
                                    } catch (\Exception $e) {
                                        \Log::error('Error querying MPESA during finalize: ' . $e->getMessage());
                                    }
                                }

                                if (!$serverConfirmed) {
                                    DB::rollBack();
                                    $output = ['success' => 0, 'msg' => __('payment.mpesa_not_confirmed') ?: 'MPESA payment not confirmed. Please wait until payment is received.'];
                                    return $output;
                                }
                            }
                        }
                    }
                }

                if ($request->session()->get('business.enable_rp') == 1) {
                    $this->transactionUtil->updateCustomerRewardPoints($contact_id, $transaction->rp_earned, $rp_earned_before, $transaction->rp_redeemed, $rp_redeemed_before);
                }

                Media::uploadMedia($business_id, $transaction, $request, 'shipping_documents', false, 'shipping_document');

                if ($transaction->type == 'sell') {

                    //Update payment status
                    $payment_status = $this->transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);
                    $transaction->payment_status = $payment_status;

                    //Update product stock
                    $this->productUtil->adjustProductStockForInvoice($status_before, $transaction, $input, true, $bcCheckout['pricingLines'] ?? null);

                    //Allocate the quantity from purchase and add mapping of
                    //purchase & sell lines in
                    //transaction_sell_lines_purchase_lines table
                    $business_details = $this->businessUtil->getDetails($business_id);
                    $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);

                    $business = ['id' => $business_id,
                        'accounting_method' => $request->session()->get('business.accounting_method'),
                        'location_id' => $input['location_id'],
                        'pos_settings' => $pos_settings,
                    ];
                    $this->transactionUtil->adjustMappingPurchaseSell($status_before, $transaction, $business, $deleted_lines);

                    //Auto send notification
                    $whatsapp_link = $this->notificationUtil->autoSendNotification($business_id, 'new_sale', $transaction, $transaction->contact);
                }

                $log_properties = [];
                if (isset($input['repair_completed_on'])) {
                    $completed_on = !empty($input['repair_completed_on']) ? $this->transactionUtil->uf_date($input['repair_completed_on'], true) : null;
                    if ($transaction->repair_completed_on != $completed_on) {
                        $log_properties['completed_on_from'] = $transaction->repair_completed_on;
                        $log_properties['completed_on_to'] = $completed_on;
                    }
                }

                $this->moduleUtil->getModuleData('after_sale_saved', ['transaction' => $transaction, 'input' => $input]);

                Media::uploadMedia($business_id, $transaction, $request, 'documents');

                $this->transactionUtil->activityLog($transaction, 'edited', $transaction_before);

                $businessCentralSync = null;
                if ($transaction_before->is_suspend && ! $transaction->is_suspend
                    && $transaction->status === 'final'
                    && $bcService->requiresSuccessfulSaleSyncFor((int) $business_id)) {
                    try {
                        $bcService->syncSale($transaction);
                    } catch (\Throwable $e) {
                        $businessCentralError = $e->getMessage();
                        throw new BusinessCentralSaleSyncFailed(
                            $e instanceof BusinessCentralSaleReconciliationRequired
                                ? $businessCentralError
                                : 'Sale was not completed in POS because Business Central rejected it: '.$businessCentralError,
                            0,
                            $e
                        );
                    }
                }

                DB::commit();
                foreach ($usedApprovalTokens as $token) {
                    $request->session()->forget('pos_line_approvals.'.$token);
                }

                $eventResponses = SellCreatedOrModified::dispatch($transaction->fresh() ?? $transaction);
                foreach ($eventResponses as $eventResponse) {
                    if (is_array($eventResponse) && ($eventResponse['integration'] ?? null) === 'business_central') {
                        $businessCentralSync = $eventResponse;
                        break;
                    }
                }

                if (($input['status'] ?? null) === 'final') {
                    $reconcileResult = $this->sellPostingAuditService->reconcileTransaction($transaction->fresh() ?? $transaction);
                    if (! empty($reconcileResult['attempted'])) {
                        \Log::info('Immediate sell posting reconciliation executed after finalize update.', [
                            'transaction_id' => $transaction->id,
                            'fixed' => (bool) ($reconcileResult['fixed'] ?? false),
                            'still_missing' => (bool) ($reconcileResult['still_missing'] ?? false),
                        ]);
                    }
                }

                if ($request->input('is_save_and_print') == 1) {
                    if (($input['status'] ?? null) === 'final'
                        && ($status_before !== 'final' || $transaction_before->is_suspend)
                        && ! $transaction->is_suspend) {
                        $bc_print_url = $this->businessCentralInvoiceUrl(
                            (int) $business_id,
                            (int) $transaction->id,
                            true
                        );
                        if (! empty($bc_print_url)) {
                            return redirect()
                                ->action([\App\Http\Controllers\SellController::class, 'index'])
                                ->with('status', ['success' => 1, 'msg' => trans('sale.pos_sale_updated')])
                                ->with('bc_print_url', $bc_print_url);
                        }
                    }

                    $url = $this->transactionUtil->getInvoiceUrl($id, $business_id);

                    return redirect()->to($url . '?print_on_load=true');
                }

                $msg = __('lang_v1.updated_success');
                $receipt = '';
                $can_print_invoice = auth()->user()->can('print_invoice');
                $invoice_layout_id = $request->input('invoice_layout_id');

                if ($input['status'] == 'draft' && $input['is_quotation'] == 0) {
                    $msg = trans('sale.draft_added');
                } elseif ($input['status'] == 'draft' && $input['is_quotation'] == 1) {
                    $msg = trans('lang_v1.quotation_updated');
                    if (!$is_direct_sale && $can_print_invoice) {
                        $receipt = $this->receiptContent($business_id, $input['location_id'], $transaction->id, null, false, true, $invoice_layout_id);
                    } else {
                        $receipt = '';
                    }
                } elseif ($input['status'] == 'final') {
                    $msg = trans('sale.pos_sale_updated');
                    if (!$is_direct_sale && $can_print_invoice) {
                        $receipt = $this->receiptContent(
                            $business_id,
                            $input['location_id'],
                            $transaction->id,
                            null,
                            false,
                            true,
                            $invoice_layout_id,
                            false,
                            null,
                            ($status_before !== 'final' || $transaction_before->is_suspend) && ! $transaction->is_suspend
                        );
                    } else {
                        $receipt = '';
                    }
                }

                $output = ['success' => 1, 'msg' => $msg, 'receipt' => $receipt];

                if (($businessCentralSync['enabled'] ?? false)
                    && ($businessCentralSync['success'] ?? null) === false) {
                    $output['business_central_sync'] = $businessCentralSync;
                    if ($is_direct_sale) {
                        $output['toast_type'] = 'warning';
                        $output['integration'] = 'business_central';
                        $output['msg'] = $businessCentralSync['message'];
                        $output['business_central_notice'] = $businessCentralSync['notice'] ?? null;
                    }
                }

                if (!empty($whatsapp_link)) {
                    $output['whatsapp_link'] = $whatsapp_link;
                }
            } else {
                $output = ['success' => 0,
                    'msg' => trans('messages.something_went_wrong'),
                ];
            }
        } catch (\Exception $e) {
            if (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack($transactionLevel);
            }
            \Log::emergency('File:' . $e->getFile() . 'Line:' . $e->getLine() . 'Message:' . $e->getMessage());
            $output = ['success' => 0,
                'msg' => $e instanceof BusinessCentralSaleSyncFailed
                    ? ($e->getPrevious() instanceof BusinessCentralSaleReconciliationRequired
                        ? $e->getPrevious()->getMessage()
                        : BusinessCentralResponseException::messageForUser($e))
                    : __('messages.something_went_wrong'),
            ];
            if ($e instanceof \Illuminate\Validation\ValidationException) {
                $output['msg'] = implode("\n", \Illuminate\Support\Arr::flatten($e->errors()));
            }
            if ($e instanceof \App\Exceptions\PurchaseSellMismatch
                || $e instanceof \App\Exceptions\AdvanceBalanceNotAvailable) {
                $output['msg'] = $e->getMessage();
            }
            if ($e instanceof BusinessCentralSaleSyncFailed) {
                $output['integration'] = 'business_central';
                $output['toast_type'] = 'error';
                $output['business_central_notice'] = $e->getPrevious() instanceof BusinessCentralSaleReconciliationRequired
                    ? 'Sale was not completed in POS; Business Central may have posted it. Reconcile before retrying.'
                    : 'Sale was not completed in POS.';
                $output['bc_submission_held'] = $e->getPrevious() instanceof BusinessCentralSaleReconciliationRequired;
            }
        }

        if (!$is_direct_sale || ($request->expectsJson() && empty($output['success']))) {
            return $output;
        } else {
            if ($input['status'] == 'draft') {
                if (isset($input['is_quotation']) && $input['is_quotation'] == 1) {
                    return redirect()
                        ->action([\App\Http\Controllers\SellController::class, 'getQuotations'])
                        ->with('status', $output);
                } else {
                    return redirect()
                        ->action([\App\Http\Controllers\SellController::class, 'getDrafts'])
                        ->with('status', $output);
                }
            } else {
                if (!empty($transaction->sub_type) && $transaction->sub_type == 'repair') {
                    return redirect()
                        ->action([\Modules\Repair\Http\Controllers\RepairController::class, 'index'])
                        ->with('status', $output);
                }

                if ($transaction->type == 'sales_order') {
                    return redirect()
                        ->action([\App\Http\Controllers\SalesOrderController::class, 'index'])
                        ->with('status', $output);
                }

                return redirect()
                    ->action([\App\Http\Controllers\SellController::class, 'index'])
                    ->with('status', $output);
            }
        }
    }

    /**
     * Function to add/edit payments for a pos sale
     */
    private function prepareChangeReturn(array &$input, int $businessId, $locationId, bool $applyDefaults = true): array
    {
        $payment = $input['payment']['change_return'] ?? [];
        unset($input['payment']['change_return']);
        if ($applyDefaults) {
            if (empty($payment['method']) && in_array('cash', array_column($input['payment'] ?? [], 'method'), true)) {
                $payment['method'] = 'cash';
            }
            $payment = TransactionPayment::resolveChangeReturnDefaults($businessId, $locationId, $payment);
        }

        return $payment ?: $this->dummyPaymentLine;
    }

    private function onlyUpdatePayment($transaction, $input)
    {
        if (!empty($input['is_credit_sale'])) {
            app(\App\Services\PosCashCheckout::class)->validateCreditSale($transaction, [], true);
        }
        //Add change return
        $change_return = $this->prepareChangeReturn(
            $input, (int) $transaction->business_id, $transaction->location_id, ! $transaction->is_direct_sale
        );

        if (($input['status'] ?? '') === 'final' && !$transaction->is_suspend && empty($input['is_credit_sale'])) {
            $cashChange = app(\App\Services\PosCashCheckout::class)->change(
                $input['payment'] ?? [], (float) $transaction->final_total, $change_return['method'] ?? '',
                app(BusinessCentralSyncService::class)->retainsManualMpesaExcessFor((int) $transaction->business_id)
            );
            if ($cashChange !== null) {
                $input['change_return'] = $cashChange;
            }
        }

        //Add change return
        $change_return['amount'] = $input['change_return'] ?? 0;
        $change_return['is_return'] = 1;
        if (!empty($input['change_return_id'])) {
            $change_return['payment_id'] = $input['change_return_id'];
        }
        $input['payment'][] = $change_return;
        $this->transactionUtil->createOrUpdatePaymentLines($transaction, $input['payment']);
        $this->cashRegisterUtil->updateSellPayments($transaction->status, $transaction, $input['payment']);

        //Update payment status
        $payment_status = $this->transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);
        $transaction_before = $transaction;
        $transaction->payment_status = $payment_status;

        if ($payment_status == 'paid') {
            $transaction->is_suspend = 0;
            $transaction->save();
        }

        $this->transactionUtil->activityLog($transaction, 'payment_edited', $transaction_before);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        if (!auth()->user()->can('sell.delete') && !auth()->user()->can('direct_sell.delete') && !auth()->user()->can('so.delete')) {
            abort(403, 'Unauthorized action.');
        }

        if (request()->ajax()) {
            $business_id = request()->session()->get('user.business_id');
            $sale = Transaction::where('business_id', $business_id)->findOrFail($id);
            $approvalToken = null;
            if (! $this->businessUtil->is_admin(auth()->user())
                && $sale->businessCentralSaleMapping()->where('status', 'synced')->exists()) {
                return response()->json([
                    'success' => false,
                    'msg' => __('lang_v1.bc_posted_sale_cashier_locked'),
                ], 409);
            }
            if ($sale->is_suspend) {
                abort_unless(auth()->user()->canAccessSuspendedSale($sale), 403);
                if ($sale->businessCentralSaleMapping()->where('status', 'synced')->exists()) {
                    return response()->json(['success' => false, 'msg' => __('lang_v1.pos_suspended_already_in_bc')], 409);
                }
                if ($sale->business->requiresPosSupervisor()) {
                    $approvalToken = request()->input('supervisor_approval');
                    $approval = is_string($approvalToken) ? request()->session()->get('pos_line_approvals.'.$approvalToken) : null;
                    if (! is_array($approval)
                        || ($approval['cashier_id'] ?? null) != auth()->id()
                        || ($approval['sale_id'] ?? null) != $sale->id
                        || ($approval['action'] ?? null) !== 'cancel'
                        || ($approval['expires_at'] ?? 0) < now()->timestamp) {
                        return response()->json(['success' => false, 'msg' => __('lang_v1.pos_supervisor_required')], 403);
                    }
                }
            }
            try {
                //Begin transaction
                DB::beginTransaction();

                $output = $this->transactionUtil->deleteSale($business_id, $id);

                DB::commit();
                if ($approvalToken && ! empty($output['success'])) {
                    request()->session()->forget('pos_line_approvals.'.$approvalToken);
                }
            } catch (\Exception $e) {
                DB::rollBack();
                \Log::emergency('File:' . $e->getFile() . 'Line:' . $e->getLine() . 'Message:' . $e->getMessage());

                $output['success'] = false;
                $output['msg'] = trans('messages.something_went_wrong');
            }

            return $output;
        }
    }

    public function getSalesOrderLines()
    {
        $business_id = request()->session()->get('user.business_id');
        $sales_order_id = request()->input('sales_order_id');
        $row_count = request()->get('product_row');
        $row_count = $row_count + 1;

        $sales_order = Transaction::where('business_id', $business_id)
            ->where('type', 'sales_order')
            ->with(['sell_lines'])
            ->find($sales_order_id);

        $html = '<table>';

        if (!empty($sales_order)) {
            foreach ($sales_order->sell_lines as $sell_line) {
                $quantity = $sell_line->quantity - $sell_line->so_quantity_invoiced;
                $sell_line->qty_available = $quantity;
                $sell_line->formatted_qty_available = $this->transactionUtil->num_f($quantity);
                $sell_line_row = $this->getSellLineRow($sell_line->variation_id, $sales_order->location_id, $quantity, $row_count, true, $sell_line);
                $html .= $sell_line_row['html_content'];
                $row_count++;
            }
        }
        $html .= '</table>';

        return [
            'html' => $html,
            'sales_order' => $sales_order,
        ];
    }

    private function getSellLineRow($variation_id, $location_id, $quantity, $row_count, $is_direct_sell, $so_line = null)
    {
        $business_id = request()->session()->get('user.business_id');
        $business_details = $this->businessUtil->getDetails($business_id);
        //Check for weighing scale barcode
        $weighing_barcode = request()->get('weighing_scale_barcode');

        $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);

        $check_qty = !empty($pos_settings['allow_overselling']) ? false : true;

        $is_sales_order = request()->has('is_sales_order') && request()->input('is_sales_order') == 'true' ? true : false;
        $is_draft = request()->has('is_draft') && request()->input('is_draft') == 'true' ? true : false;

        if ($is_sales_order || !empty($so_line) || $is_draft) {
            $check_qty = false;
        }

        if (request()->input('disable_qty_alert') === 'true') {
            $pos_settings['allow_overselling'] = true;
        }

        try {
            $product = $this->productUtil->getDetailsFromVariation($variation_id, $business_id, $location_id, $check_qty);
        } catch (ModelNotFoundException $e) {
            if ($check_qty
                && BusinessLocation::where('business_id', $business_id)->whereKey($location_id)->exists()
                && User::can_access_this_location($location_id, $business_id)) {
                $variation = Variation::whereKey($variation_id)
                    ->whereHas('product', function ($query) use ($business_id) {
                        $query->where('business_id', $business_id)->where('enable_stock', 1);
                    })
                    ->whereHas('product_variation')
                    ->with('product.unit')
                    ->first();
                if ($variation) {
                    $available = $this->productUtil->getCurrentStock($variation_id, $location_id);
                    if ($available <= 0) {
                        return [
                            'success' => false,
                            'msg' => __('lang_v1.item_out_of_stock').'. '.__('validation.custom-messages.quantity_not_available', [
                                'qty' => $this->productUtil->num_f($available, false, null, true),
                                'unit' => $variation->product->unit->short_name ?? '',
                            ]),
                        ];
                    }
                }
            }

            throw $e;
        }

        if (!isset($product->quantity_ordered)) {
            $product->quantity_ordered = $quantity;
        }

        $product->secondary_unit_quantity = !isset($product->secondary_unit_quantity) ? 0 : $product->secondary_unit_quantity;

        $product->formatted_qty_available = $this->productUtil->num_f($product->qty_available, false, null, true);

        $sub_units = $this->productUtil->getSubUnits($business_id, $product->unit_id, false, $product->product_id);

        if (Schema::hasTable('product_unit_conversions')) {
            $default_sale_unit_id = DB::table('product_unit_conversions')
                ->where('business_id', $business_id)
                ->where('product_id', $product->product_id)
                ->where('is_sale_default', 1)
                ->value('unit_id');

            if (empty($default_sale_unit_id)) {
                $common_settings = session()->get('business.common_settings', []);
                $default_sale_unit_id = ! empty($common_settings['default_sale_unit_id']) ? (int) $common_settings['default_sale_unit_id'] : null;
            }

            if (! empty($default_sale_unit_id) && isset($sub_units[$default_sale_unit_id])) {
                $product->sub_unit_id = (int) $default_sale_unit_id;
            }
        }

        $unit_page = request()->input('default_sale_unit_page');
        $unit_setting = null;
        if (empty($so_line) && request()->get('type') != 'sell-return') {
            if ($unit_page === 'direct' && $is_direct_sell && ! $is_sales_order && ! $is_draft) {
                $unit_setting = 'default_direct_sale_unit_id';
            } elseif ($unit_page === 'pos' && ! $is_direct_sell) {
                $unit_setting = 'default_pos_sale_unit_id';
            }
        }
        $preferred_unit_id = $unit_setting !== null ? ($business_details->common_settings[$unit_setting] ?? null) : null;
        if (! empty($preferred_unit_id) && isset($sub_units[$preferred_unit_id])) {
            $product->sub_unit_id = (int) $preferred_unit_id;
        }
        if (!empty($weighing_barcode)) {
            $product->sub_unit_id = $product->unit_id;
            if ($quantity != floor($quantity) && !$product->unit_allow_decimal) {
                return ['success' => false, 'msg' => __('lang_v1.weighing_scan_whole_unit')];
            }
        }

        //Get customer group and change the price accordingly
        $customer_id = request()->get('customer_id', null);
        $cg = $this->contactUtil->getCustomerGroup($business_id, $customer_id);
        $percent = (empty($cg) || empty($cg->amount) || $cg->price_calculation_type != 'percentage') ? 0 : $cg->amount;
        $product->default_sell_price = $product->default_sell_price + ($percent * $product->default_sell_price / 100);
        $product->sell_price_inc_tax = $product->sell_price_inc_tax + ($percent * $product->sell_price_inc_tax / 100);

        $tax_dropdown = TaxRate::forBusinessDropdown($business_id, true, true);

        $enabled_modules = $this->transactionUtil->allModulesEnabled();

        //Get lot number dropdown if enabled
        $lot_numbers = [];
        if (request()->session()->get('business.enable_lot_number') == 1 || request()->session()->get('business.enable_product_expiry') == 1) {
            $lot_number_obj = $this->transactionUtil->getLotNumbersFromVariation($variation_id, $business_id, $location_id, true);
            foreach ($lot_number_obj as $lot_number) {
                $lot_number->qty_formated = $this->productUtil->num_f($lot_number->qty_available);
                $lot_numbers[] = $lot_number;
            }
        }
        $product->lot_numbers = $lot_numbers;

        $purchase_line_id = request()->get('purchase_line_id');

        $price_group = request()->input('price_group');
        if (!empty($price_group)) {
            $variation_group_prices = $this->productUtil->getVariationGroupPrice($variation_id, $price_group, $product->tax_id);

            if (!empty($variation_group_prices['price_inc_tax'])) {
                $product->sell_price_inc_tax = $variation_group_prices['price_inc_tax'];
                $product->default_sell_price = $variation_group_prices['price_exc_tax'];
            }
        }

        $warranties = $this->__getwarranties();

        $vat = \App\Services\BusinessCentralVatService::forCurrentSettings();
        if (request()->get('type') !== 'sell-return' && $vat->enabledFor((int) $business_id)) {
            $vatProduct = Product::where('business_id', $business_id)->findOrFail($product->product_id);
            $vatSetup = $vat->taxFor($vatProduct->sku, (int) $customer_id);
            $product->tax_id = $vatSetup['taxId'];
            $product->sell_price_inc_tax = $product->default_sell_price * (1 + $vatSetup['rate'] / 100);
            $product->item_tax = $product->sell_price_inc_tax - $product->default_sell_price;
            $product->bc_vat_customer_id = (int) $customer_id;
            $amount = $vat->rounding((int) $customer_id)->lines([[
                'quantity' => 1, 'unitPrice' => (float) $product->default_sell_price,
                'discountType' => 'fixed', 'discount' => 0, 'rate' => $vatSetup['rate'], 'group' => $vatSetup['group'],
            ]])[0];
            $product->sell_price_inc_tax = $amount['gross'];
            $product->item_tax = $amount['vat'];
        }

        $output['success'] = true;
        $output['enable_sr_no'] = $product->enable_sr_no;

        $waiters = [];
        if ($this->productUtil->isModuleEnabled('service_staff') && !empty($pos_settings['inline_service_staff'])) {
            $waiters_enabled = true;
            $waiters = $this->productUtil->serviceStaffDropdown($business_id, $location_id);
        }

        $last_sell_line = null;
        if ($is_direct_sell) {
            $last_sell_line = $this->getLastSellLineForCustomer($variation_id, $customer_id, $location_id);
        }

        if (request()->get('type') == 'sell-return') {
            $output['html_content'] = view('sell_return.partials.product_row')
                ->with(compact('product', 'row_count', 'tax_dropdown', 'enabled_modules', 'sub_units'))
                ->render();
        } else {
            $is_cg = !empty($cg->id) ? true : false;

            //Business Central style line layout, requested only by the Add Sale
            //page when the BC inline entry row is present; re-checked server side
            $bc_line_layout = ! empty($is_direct_sell)
                && request()->boolean('bc_line_layout')
                && app(BusinessCentralSyncService::class)->enabledFor((int) $business_id);

            $discount = $this->productUtil->getProductDiscount($product, $business_id, $location_id, $is_cg, $price_group, $variation_id);

            if ($is_direct_sell) {
                $edit_discount = auth()->user()->can('edit_product_discount_from_sale_screen');
                $edit_price = auth()->user()->can('edit_product_price_from_sale_screen');
            } else {
                $edit_discount = auth()->user()->can('edit_product_discount_from_pos_screen');
                $edit_price = auth()->user()->can('edit_product_price_from_pos_screen');
            }

            $output['html_content'] = view('sale_pos.product_row')
                ->with(compact('product', 'row_count', 'tax_dropdown', 'enabled_modules', 'pos_settings', 'sub_units', 'discount', 'waiters', 'edit_discount', 'edit_price', 'purchase_line_id', 'warranties', 'quantity', 'is_direct_sell', 'so_line', 'is_sales_order', 'last_sell_line', 'bc_line_layout'))
                ->render();
        }

        return $output;
    }

    /**
     * Finds last sell line of a variation for the customer for a location
     */
    private function getLastSellLineForCustomer($variation_id, $customer_id, $location_id)
    {
        $sell_line = TransactionSellLine::join('transactions as t', 't.id', '=', 'transaction_sell_lines.transaction_id')
            ->where('t.location_id', $location_id)
            ->where('t.contact_id', $customer_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->where('transaction_sell_lines.variation_id', $variation_id)
            ->orderBy('t.transaction_date', 'desc')
            ->select('transaction_sell_lines.*')
            ->first();

        return $sell_line;
    }

    /**
     * Returns the HTML row for a product in POS
     *
     * @param  int  $variation_id
     * @param  int  $location_id
     * @return \Illuminate\Http\Response
     */
    public function getProductRow($variation_id, $location_id)
    {
        $output = [];

        try {
            $row_count = request()->get('product_row');
            $row_count = $row_count + 1;
            $quantity = request()->get('quantity', 1);
            $weighing_barcode = request()->get('weighing_scale_barcode', null);

            $is_direct_sell = false;
            if (request()->get('is_direct_sell') == 'true') {
                $is_direct_sell = true;
            }

            if (!empty($weighing_barcode)) {
                $product_details = $this->__parseWeighingBarcode($weighing_barcode);
                if ($product_details['success']) {
                    $variation_id = $product_details['variation_id'];
                    $quantity = $product_details['qty'];
                } else {
                    $output['success'] = false;
                    $output['msg'] = $product_details['msg'];

                    return $output;
                }
            }

            $output = $this->getSellLineRow($variation_id, $location_id, $quantity, $row_count, $is_direct_sell);
            if (! $output['success']) {
                return $output;
            }

            if ($this->transactionUtil->isModuleEnabled('modifiers') && !$is_direct_sell) {
                $variation = Variation::find($variation_id);
                $business_id = request()->session()->get('user.business_id');
                $this_product = Product::where('business_id', $business_id)
                    ->with(['modifier_sets'])
                    ->find($variation->product_id);
                if (count($this_product->modifier_sets) > 0) {
                    $product_ms = $this_product->modifier_sets;
                    $output['html_modifier'] = view('restaurant.product_modifier_set.modifier_for_product')
                        ->with(compact('product_ms', 'row_count'))->render();
                }
            }
        } catch (ModelNotFoundException $e) {
            \Log::warning('SellPosController::getProductRow missing variation', [
                'variation_id' => $variation_id,
                'location_id' => $location_id,
                'message' => $e->getMessage(),
            ]);

            $output['success'] = false;
            $output['msg'] = __('lang_v1.some_error_in_input_field') ?: 'The selected product is no longer available. Refresh and try again.';
        } catch (\App\Exceptions\BusinessCentralConfigurationException $e) {
            \Log::warning('BC VAT configuration prevented adding a sale item.', ['message' => $e->getMessage()]);
            $output['success'] = false;
            $output['msg'] = $e->getMessage();
        } catch (\Exception $e) {
            \Log::emergency('File:' . $e->getFile() . 'Line:' . $e->getLine() . 'Message:' . $e->getMessage());

            $output['success'] = false;
            $output['msg'] = __('messages.something_went_wrong');
        }

        return $output;
    }

    /**
     * Returns the HTML row for a payment in POS
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function getPaymentRow(Request $request)
    {
        $business_id = request()->session()->get('user.business_id');

        $row_index = $request->input('row_index');
        $location_id = $request->input('location_id');
        $removable = true;
        $payment_types = $this->productUtil->payment_types($location_id, true);
        $business = Business::findOrFail($business_id);
        $pos_settings = json_decode($business->pos_settings ?? '{}', true);
        $pos_card_disabled = $request->boolean('is_pos_checkout') && !empty($pos_settings['disable_card']);

        $payment_line = $this->dummyPaymentLine;

        //Accounts
        $accounts = [];
        if ($this->moduleUtil->isModuleEnabled('account')) {
            $accounts = Account::forDropdown($business_id, true, false, true);
        }

        return view('sale_pos.partials.payment_row')
            ->with(compact('payment_types', 'row_index', 'removable', 'payment_line', 'accounts', 'pos_card_disabled'));
    }

    /**
     * Returns recent transactions
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    /**
     * Live Business Central posting status for the sale currently being
     * finalized, polled by the POS page so the cashier sees progress
     * instead of a silent spinner.
     */
    public function businessCentralPostStatus(Request $request)
    {
        return response()->json(
            \App\Services\BusinessCentralSyncService::salePostStatus((string) $request->query('token', ''))
        );
    }

    public function getRecentTransactions(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $user_id = $request->session()->get('user.id');
        $transaction_status = $request->get('status');

        $query = Transaction::where('business_id', $business_id)
            ->where('transactions.type', 'sell')
            ->where('is_direct_sale', 0);

        $user = $request->user();
        $is_admin = $this->businessUtil->is_admin($user);
        $can_view_all = $transaction_status === 'final'
            && ($is_admin || $user->hasAnyPermission(['sell.view', 'direct_sell.view']));
        if (! $can_view_all) {
            $query->where('transactions.created_by', $user_id);
        }
        $locations = $user->permitted_locations();
        if ($locations !== 'all') {
            $query->whereIn('transactions.location_id', $locations);
        }
        if (! $is_admin && ! $user->isPosSupervisor()) {
            $query->where(function ($query) use ($user_id) {
                $query->where('transactions.is_suspend', 0)
                    ->orWhereNull('transactions.is_suspend')
                    ->orWhere('transactions.created_by', $user_id);
            });
        }
        if ($can_view_all && ! $is_admin) {
            $statuses = [];
            foreach (['view_paid_sells_only' => 'paid', 'view_due_sells_only' => 'due', 'view_partial_sells_only' => 'partial'] as $permission => $status) {
                if ($user->can($permission)) {
                    $statuses[] = $status;
                }
            }
            if ($statuses && $user->can('view_overdue_sells_only')) {
                $query->where(function ($query) use ($statuses) {
                    $query->whereIn('transactions.payment_status', $statuses)->orWhere(function ($query) {
                        $query->OverDue();
                    });
                });
            } elseif ($statuses) {
                $query->whereIn('transactions.payment_status', $statuses);
            } elseif ($user->can('view_overdue_sells_only')) {
                $query->OverDue();
            }
        }

        if ($transaction_status == 'quotation') {
            $query->where('transactions.status', 'draft')
                ->where('sub_status', 'quotation');
        } elseif ($transaction_status == 'draft') {
            $query->where('transactions.status', 'draft')
                ->whereNull('sub_status');
        } else {
            $query->where('transactions.status', $transaction_status);
        }

        $transaction_sub_type = $request->get('transaction_sub_type');
        if (!empty($transaction_sub_type)) {
            $query->where('transactions.sub_type', $transaction_sub_type);
        } else {
            $query->where('transactions.sub_type', null);
        }

        $transactions = $query->orderBy('transactions.created_at', 'desc')
            ->groupBy('transactions.id')
            ->select('transactions.*')
            ->with(['contact', 'table'])
            ->limit(10)
            ->get();

        return view('sale_pos.partials.recent_transactions')
            ->with(compact('transactions', 'transaction_sub_type'));
    }

    /**
     * Prints invoice for sell
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function printInvoice(Request $request, $transaction_id)
    {
        if (request()->ajax()) {
            try {
                $output = ['success' => 0,
                    'msg' => trans('messages.something_went_wrong'),
                ];

                $user = auth()->user();
                $isAdmin = $user->role === 'admin';
                
                // Build query based on user role
                $query = Transaction::where('id', $transaction_id)->with(['location']);
                
                if (!$isAdmin) {
                    $business_id = $request->session()->get('user.business_id');
                    $query->where('business_id', $business_id);
                }

                $transaction = $query->first();

                if (empty($transaction)) {
                    return $output;
                }

                $business_id = (int) $transaction->business_id;
                $printer_type = 'browser';
                if (!empty(request()->input('check_location')) && request()->input('check_location') == true) {
                    $printer_type = $transaction->location->receipt_printer_type;
                }

                $is_package_slip = !empty($request->input('package_slip')) ? true : false;
                $is_delivery_note = !empty($request->input('delivery_note')) ? true : false;

                $invoice_layout_id = $transaction->is_direct_sale ? $transaction->location->sale_invoice_layout_id : null;
                $receipt = $this->receiptContent($business_id, $transaction->location_id, $transaction_id, $printer_type, $is_package_slip, false, $invoice_layout_id, $is_delivery_note);

                if (!empty($receipt)) {
                    $output = ['success' => 1, 'receipt' => $receipt];
                }
            } catch (\Exception $e) {
                \Log::emergency('File:' . $e->getFile() . 'Line:' . $e->getLine() . 'Message:' . $e->getMessage());

                $output = ['success' => 0,
                    'msg' => trans('messages.something_went_wrong'),
                ];
            }

            return $output;
        }
    }

    public function printBusinessCentralInvoice(Request $request, $transaction_id)
    {
        abort_unless(auth()->user()->can('print_invoice'), 403, 'Unauthorized action.');

        $query = Transaction::where('id', $transaction_id)
            ->where('type', 'sell')
            ->where('status', 'final');
        if (auth()->user()->role !== 'admin') {
            $query->where('business_id', $request->session()->get('user.business_id'));
        }
        $transaction = $query->firstOrFail();

        $service = app(BusinessCentralSyncService::class);
        abort_unless(
            $service->enabledFor((int) $transaction->business_id),
            404,
            'Business Central integration is not enabled for this business.'
        );

        $mapping = BusinessCentralMapping::where('business_id', $transaction->business_id)
            ->where('entity_type', 'sale')
            ->where('local_id', $transaction->id)
            ->where('status', 'synced')
            ->whereNotNull('bc_id')
            ->firstOrFail();

        try {
            $settings = AdminSetting::firstOrFail();
            $client = new BusinessCentralClient($settings);
            $renderedReportId = null;
            $is_initial_print = $request->boolean('initial_print')
                && URL::hasValidSignature($request);

            //No fallback to another report or the Print/Send API layout:
            //if BC refuses (e.g. the user lacks reprint permission), the BC
            //error is surfaced instead of printing a different document.
            if ($client->hasSalesCodeunit() && ! $is_initial_print) {
                $pdf = $client->reprintSalesInvoiceReportPdf($mapping->bc_id, $renderedReportId);
            } elseif ($client->hasSalesCodeunit()) {
                $pdf = $client->salesInvoiceReportPdf($mapping->bc_id, $renderedReportId);
            } else {
                //Standard API path: no caching, so BC re-checks read permission
                //on every print.
                $pdf = $client->salesInvoicePdf($mapping->bc_id);
            }
        } catch (\Throwable $e) {
            \Log::warning('Business Central invoice PDF download failed.', [
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
            ]);

            $bcMessage = mb_substr(trim(strip_tags($e->getMessage())), 0, 500);

            if ($request->input('format') === 'html') {
                return response()->json(['success' => 0,
                    'msg' => $bcMessage !== '' ? $bcMessage : 'Business Central could not provide this invoice PDF.']);
            }

            abort(502, 'Business Central could not provide this invoice PDF: '.$bcMessage);
        }

        $invoiceNumber = $mapping->bc_number ?: $transaction->invoice_no;

        //In-page printable version: the BC report pages as images, printed
        //through the normal receipt section so the print dialog pops up
        //exactly like non-integrated receipts (no new tab).
        if ($request->input('format') === 'html') {
            try {
                if ($client->hasSalesCodeunit() && $renderedReportId === null
                    && (int) $settings->business_central_unregistered_invoice_report_id > 0
                    && in_array(50163, [
                        (int) $settings->business_central_invoice_report_id,
                        (int) $settings->business_central_unregistered_invoice_report_id,
                    ], true)) {
                    throw new \DomainException('Update the BreMac POS BC extension before printing: BC did not identify the selected invoice report.');
                }
                $html = $this->businessCentralPdfToPrintableHtml($pdf, $renderedReportId === 50163);

                return response()->json([
                    'success' => 1,
                    'html' => $html,
                    'print_title' => $invoiceNumber,
                    'thermal_receipt' => $renderedReportId === 50163,
                ]);
            } catch (\Throwable $e) {
                \Log::warning('Business Central invoice PDF to image conversion failed.', [
                    'transaction_id' => $transaction->id,
                    'error' => $e->getMessage(),
                ]);

                return response()->json(['success' => 0,
                    'msg' => $e instanceof \DomainException
                        ? $e->getMessage()
                        : 'The Business Central invoice could not be prepared for printing.']);
            }
        }

        $filename = 'BC-Invoice-'.preg_replace('/[^A-Za-z0-9._-]+/', '-', $invoiceNumber).'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Converts a BC invoice PDF into print-ready HTML (one full-width image
     * per page) using poppler's pdftoppm.
     */
    private function businessCentralPdfToPrintableHtml(string $pdf, bool $thermalReceipt = false): string
    {
        $cacheKey = 'bc-invoice-print-html-'.($thermalReceipt ? 'receipt-80mm-v4-' : '').md5($pdf);

        return \Cache::remember($cacheKey, now()->addHours(12), function () use ($pdf, $thermalReceipt) {
            $pdfPath = tempnam(sys_get_temp_dir(), 'bcinv');
            $pagePrefix = $pdfPath.'_pg';
            try {
                file_put_contents($pdfPath, $pdf);

                $dpi = $thermalReceipt ? 300 : 150;
                $process = new \Symfony\Component\Process\Process([
                    'pdftoppm', '-png', '-r', (string) $dpi, $pdfPath, $pagePrefix,
                ]);
                $process->setTimeout(60);
                $process->mustRun();

                $pages = glob($pagePrefix.'-*.png') ?: [];
                sort($pages, SORT_NATURAL);
                if (empty($pages)) {
                    throw new \RuntimeException('pdftoppm produced no pages for the BC invoice PDF.');
                }

                if ($thermalReceipt) {
                    return $this->businessCentralThermalReceiptHtml($pages, $dpi);
                }

                $html = '<div class="bc-invoice-pages">';
                $lastIndex = count($pages) - 1;
                foreach ($pages as $index => $page) {
                    $style = 'width:100%;display:block;'
                        .($index < $lastIndex ? 'page-break-after:always;' : '');
                    $html .= '<img src="data:image/png;base64,'
                        .base64_encode((string) file_get_contents($page))
                        .'" style="'.$style.'">';
                }

                return $html.'</div>';
            } finally {
                @unlink($pdfPath);
                foreach (glob($pagePrefix.'-*.png') ?: [] as $page) {
                    @unlink($page);
                }
            }
        });
    }

    private function businessCentralThermalReceiptHtml(array $pages, int $dpi): string
    {
        $rollWidthMm = 79.9;
        $rollWidthPixels = (int) floor($rollWidthMm * $dpi / 25.4);
        $bottomMarginPixels = (int) ceil(2 * $dpi / 25.4);
        $stripHeightPixels = (int) floor(10 * $dpi / 25.4);
        $images = [];
        $totalHeightPixels = 0;

        foreach ($pages as $page) {
            $image = imagecreatefrompng($page);
            if ($image === false) {
                throw new \RuntimeException('Unable to read a rendered Business Central receipt page.');
            }
            try {
                $width = imagesx($image);
                $height = imagesy($image);
                //Pin the top-left corner so GD's native crop gives the ink's right and bottom bounds.
                $firstPixel = imagecolorat($image, 0, 0);
                imagesetpixel($image, 0, 0, imagecolorallocate($image, 0, 0, 0));
                $bounds = imagecropauto($image, IMG_CROP_WHITE);
                imagesetpixel($image, 0, 0, $firstPixel);
                if ($bounds === false) {
                    throw new \RuntimeException('Unable to detect Business Central receipt page bounds.');
                }
                $inkWidth = imagesx($bounds);
                $inkHeight = imagesy($bounds);
                imagedestroy($bounds);

                if ($inkWidth > $rollWidthPixels) {
                    throw new \DomainException('The BC receipt contains content outside 80 mm. Adjust report 50163 in Business Central before printing.');
                }
                if ($inkWidth === 1 && $inkHeight === 1 && ($firstPixel & 0xFFFFFF) === 0xFFFFFF) {
                    continue;
                }
                $cropWidth = min($width, $rollWidthPixels);
                $cropHeight = min($height, $inkHeight + $bottomMarginPixels);
                for ($top = 0; $top < $cropHeight; $top += $stripHeightPixels) {
                    $strip = imagecrop($image, [
                        'x' => 0,
                        'y' => $top,
                        'width' => $cropWidth,
                        'height' => min($stripHeightPixels, $cropHeight - $top),
                    ]);
                    if ($strip === false) {
                        throw new \RuntimeException('Unable to crop a Business Central receipt page.');
                    }
                    try {
                        if (! imagepng($strip, $page)) {
                            throw new \RuntimeException('Unable to save a Business Central receipt page.');
                        }
                    } finally {
                        imagedestroy($strip);
                    }
                    $images[] = [
                        'data' => base64_encode((string) file_get_contents($page)),
                        'width_mm' => $cropWidth * 25.4 / $dpi,
                    ];
                }
                $totalHeightPixels += $cropHeight;
            } finally {
                imagedestroy($image);
            }
        }

        if (empty($images)) {
            throw new \DomainException('The Business Central receipt is blank.');
        }
        $heightMm = $totalHeightPixels * 25.4 / $dpi;
        if ($heightMm > 5000) {
            throw new \DomainException('The Business Central receipt is too long to print safely on an 80 mm roll.');
        }

        $widthMm = number_format($rollWidthMm, 1, '.', '');
        $html = '<style>@media print { @page { size: auto; margin: 0; }'
            .' html, body { margin: 0; padding: 0; }'
            .' .bc-thermal-receipt { width: '.$widthMm.'mm; margin: 0; padding: 0; } }</style>'
            .'<div class="bc-invoice-pages bc-thermal-receipt">';
        foreach ($images as $image) {
            $html .= '<img src="data:image/png;base64,'.$image['data'].'" style="display:block;width:'
                .number_format($image['width_mm'], 3, '.', '').'mm;height:auto;">';
        }

        return $html.'</div>';
    }

    /**
     * Gives suggetion for product based on category
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function getProductSuggestion(Request $request)
    {
        if ($request->ajax()) {
            $category_id = $request->get('category_id');
            $brand_id = $request->get('brand_id');
            $location_id = $request->get('location_id');
            $term = $request->get('term');

            $check_qty = false;
            $business_id = $request->session()->get('user.business_id');
            $business = $request->session()->get('business');
            $pos_settings = empty($business->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business->pos_settings, true);

            $products = Variation::join('products as p', 'variations.product_id', '=', 'p.id')
                ->join('product_locations as pl', 'pl.product_id', '=', 'p.id')
                ->join('units as u', 'p.unit_id', '=', 'u.id')
                ->leftjoin(
                    'variation_location_details AS VLD',
                    function ($join) use ($location_id) {
                        $join->on('variations.id', '=', 'VLD.variation_id');

                        //Include Location
                        if (!empty($location_id)) {
                            $join->where(function ($query) use ($location_id) {
                                $query->where('VLD.location_id', '=', $location_id);
                                //Check null to show products even if no quantity is available in a location.
                                //TODO: Maybe add a settings to show product not available at a location or not.
                                $query->orWhereNull('VLD.location_id');
                            });
                        }
                    }
                )
                ->where('p.business_id', $business_id)
                ->where('p.type', '!=', 'modifier')
                ->where('p.is_inactive', 0)
                ->where('p.not_for_selling', 0)
            //Hide products not available in the selected location
                ->where(function ($q) use ($location_id) {
                    $q->where('pl.location_id', $location_id);
                });

            //Include search
            if (!empty($term)) {
                $products->where(function ($query) use ($term) {
                    $query->where('p.name', 'like', '%' . $term . '%');
                    $query->orWhere('sku', 'like', '%' . $term . '%');
                    $query->orWhere('sub_sku', 'like', '%' . $term . '%');
                });
            }

            //Include check for quantity
            if ($check_qty) {
                $products->where('VLD.qty_available', '>', 0);
            }

            if (!empty($category_id) && ($category_id != 'all')) {
                $products->where(function ($query) use ($category_id) {
                    $query->where('p.category_id', $category_id);
                    $query->orWhere('p.sub_category_id', $category_id);
                });
            }
            if (!empty($brand_id) && ($brand_id != 'all')) {
                $products->where('p.brand_id', $brand_id);
            }

            if (!empty($request->get('is_enabled_stock'))) {
                $is_enabled_stock = 0;
                if ($request->get('is_enabled_stock') == 'product') {
                    $is_enabled_stock = 1;
                }

                $products->where('p.enable_stock', $is_enabled_stock);
            }

            if (!empty($request->get('repair_model_id'))) {
                $products->where('p.repair_model_id', $request->get('repair_model_id'));
            }

            $products = $products->select(
                'p.id as product_id',
                'p.name',
                'p.type',
                'p.enable_stock',
                'p.image as product_image',
                'variations.id',
                'variations.name as variation',
                'VLD.qty_available',
                'variations.default_sell_price as selling_price',
                'variations.sub_sku',
                'u.short_name as unit'
            )
                ->with(['media', 'group_prices'])
                ->orderBy('p.name', 'asc')
                ->paginate(50);

            $price_groups = SellingPriceGroup::where('business_id', $business_id)->active()->pluck('name', 'id');

            $allowed_group_prices = [];
            foreach ($price_groups as $key => $value) {
                if (auth()->user()->can('selling_price_group.' . $key)) {
                    $allowed_group_prices[$key] = $value;
                }
            }

            $show_prices = !empty($pos_settings['show_pricing_on_product_sugesstion']);

            return view('sale_pos.partials.product_list')
                ->with(compact('products', 'allowed_group_prices', 'show_prices'));
        }
    }

    /**
     * Shows invoice url.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function showInvoiceUrl($id)
    {
        // if (!auth()->user()->can('sell.update')) {
        //     abort(403, 'Unauthorized action.');
        // }

        if (request()->ajax()) {
            $business_id = request()->session()->get('user.business_id');
            $transaction = Transaction::where('business_id', $business_id)
                ->findorfail($id);
            $url = $this->transactionUtil->getInvoiceUrl($id, $business_id);

            return view('sale_pos.partials.invoice_url_modal')
                ->with(compact('transaction', 'url'));
        }
    }

    /**
     * Shows invoice to guest user.
     *
     * @param  string  $token
     * @return \Illuminate\Http\Response
     */
    public function showInvoice($token)
    {
        $transaction = Transaction::where('invoice_token', $token)->with(['business', 'location'])->first();

        if (!empty($transaction)) {
            $invoice_layout_id = $transaction->is_direct_sale ? $transaction->location->sale_invoice_layout_id : null;

            $receipt = $this->receiptContent($transaction->business_id, $transaction->location_id, $transaction->id, 'browser', false, false, $invoice_layout_id);
            $pos_settings = empty($transaction->business->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($transaction->business->pos_settings, true);
            $payment_link = '';
            if (!empty($pos_settings['enable_payment_link']) && $transaction->payment_status != 'paid') {
                $payment_link = $this->transactionUtil->getInvoicePaymentLink($transaction->id, $transaction->business_id);
            }

            $title = $transaction->business->name . ' | ' . $transaction->invoice_no;

            //Authenticated users with print rights get the BC report instead of
            //the POS receipt (e.g. Add Sale "save and print"); guest links keep
            //the POS receipt since the BC print endpoint requires auth.
            $bc_invoice_url = null;
            if (auth()->check() && auth()->user()->can('print_invoice') && !empty($receipt['bc_invoice_url'])) {
                $bc_invoice_url = $receipt['bc_invoice_url'];
            }

            return view('sale_pos.partials.show_invoice')
                ->with(compact('receipt', 'title', 'payment_link', 'bc_invoice_url'));
        } else {
            exit(__('messages.something_went_wrong'));
        }
    }

    /**
     * Allows payment for the invoice by guest user.
     *
     * @param  string  $token
     * @return \Illuminate\Http\Response
     */
    public function invoicePayment($token)
    {
        $transaction = Transaction::where('invoice_token', $token)->with(['business', 'contact', 'location'])->first();
        $business = $transaction->business;
        $business_details = $this->businessUtil->getDetails($business->id);
        $pos_settings = empty($business->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business->pos_settings, true);

        if (!empty($transaction) && $transaction->status == 'final' && !empty($pos_settings['enable_payment_link'])) {
            $title = $transaction->business->name . ' | ' . $transaction->invoice_no;
            $paid_amount = $this->transactionUtil->getTotalPaid($transaction->id);
            $total_payable = $transaction->final_total - $paid_amount;

            $total_payable_formatted = $this->transactionUtil->num_f($total_payable, true, $business_details);
            $date_formatted = $this->transactionUtil->format_date($transaction->transaction_date, true, $business_details);
            $total_amount = $this->transactionUtil->num_f($transaction->final_total, true, $business_details);
            $total_paid = $this->transactionUtil->num_f($paid_amount, true, $business_details);

            return view('sale_pos.partials.guest_payment_form')
                ->with(compact('transaction', 'title', 'pos_settings', 'total_payable', 'total_payable_formatted', 'date_formatted', 'total_amount', 'total_paid', 'business_details'));
        } else {
            exit(__('messages.something_went_wrong'));
        }
    }

    public function pay_razorpay($transaction, $total_payable, $request)
    {
        $pos_settings = empty($transaction->business->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($transaction->business->pos_settings, true);

        $razorpay_payment_id = $request->razorpay_payment_id;
        $razorpay_api = new Api($pos_settings['razor_pay_key_id'], $pos_settings['razor_pay_key_secret']);
        $payment = $razorpay_api->payment->fetch($razorpay_payment_id)->capture(['amount' => $total_payable * 100]); // Captures a payment

        if (empty($payment->error_code)) {
            return $payment->id;
        } else {
            $error_description = $payment->error_description;

            \Log::emergency($payment->error_description);
            throw new \Exception($error_description);
        }
    }

    public function pay_stripe($transaction, $total_payable, $request)
    {
        $pos_settings = empty($transaction->business->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($transaction->business->pos_settings, true);

        Stripe::setApiKey($pos_settings['stripe_secret_key']);

        $metadata = ['stripe_email' => $request->stripeEmail];

        $business_details = $this->businessUtil->getDetails($transaction->business->id);

        $charge = Charge::create([
            'amount' => $total_payable * 100,
            'currency' => strtolower($business_details->currency_code),
            'source' => $request->stripeToken,
            'metadata' => $metadata,
        ]);

        return $charge->id;
    }

    public function confirmPayment($id, Request $request)
    {
        try {
            $transaction = Transaction::with(['business'])->find($id);

            $transaction_before = $transaction->replicate();

            $payment_link = $this->transactionUtil->getInvoicePaymentLink($transaction->id, $transaction->business_id);

            $paid_amount = $this->transactionUtil->getTotalPaid($transaction->id);
            $total_payable = $transaction->final_total - $paid_amount;

            $pay_function = 'pay_' . $request->gateway;

            $payment_id = $this->$pay_function($transaction, $total_payable, $request);

            if (!empty($payment_id)) {
                DB::beginTransaction();
                $ref_count = $this->transactionUtil->setAndGetReferenceCount('sell_payment', $transaction->business_id);
                $payment_ref_no = $this->transactionUtil->generateReferenceNumber('sell_payment', $ref_count, $transaction->business_id);

                $data = [
                    'paid_on' => \Carbon::now()->toDateTimeString(),
                    'transaction_id' => $transaction->id,
                    'amount' => $total_payable,
                    'payment_for' => $transaction->contact_id,
                    'method' => 'cash',
                    'note' => $payment_id,
                    'paid_through_link' => 1,
                    'gateway' => $request->gateway,
                    'business_id' => $transaction->business_id,
                    'payment_ref_no' => $payment_ref_no,
                ];

                $tp = TransactionPayment::create($data);

                $payment_status = $this->transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);
                $transaction->payment_status = $payment_status;

                $this->transactionUtil->activityLog($transaction, 'payment_edited', $transaction_before);
                DB::commit();

                $output = [
                    'success' => 1,
                    'msg' => __('purchase.payment_added_success'),
                ];
            } else {
                $output = [
                    'success' => 0,
                    'msg' => __('messages.something_went_wrong'),
                ];
            }
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency('File:' . $e->getFile() . 'Line:' . $e->getLine() . 'Message:' . $e->getMessage());
            $output = [
                'success' => 0,
                'msg' => __('messages.something_went_wrong'),
            ];
        }

        return redirect($payment_link)->with('status', $output);
    }

    /**
     * Display a listing of the recurring invoices.
     *
     * @return \Illuminate\Http\Response
     */
    public function listSubscriptions()
    {
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('direct_sell.access')) {
            abort(403, 'Unauthorized action.');
        }

        if (request()->ajax()) {
            $business_id = request()->session()->get('user.business_id');

            $sells = Transaction::leftJoin('contacts', 'transactions.contact_id', '=', 'contacts.id')
                ->leftJoin('transaction_payments as tp', 'transactions.id', '=', 'tp.transaction_id')
                ->join(
                    'business_locations AS bl',
                    'transactions.location_id',
                    '=',
                    'bl.id'
                )
                ->where('transactions.business_id', $business_id)
                ->where('transactions.type', 'sell')
                ->where('transactions.status', 'final')
                ->where('transactions.is_recurring', 1)
                ->select(
                    'transactions.id',
                    'transactions.transaction_date',
                    'transactions.is_direct_sale',
                    'transactions.invoice_no',
                    'contacts.name',
                    'transactions.subscription_no',
                    'bl.name as business_location',
                    'transactions.recur_parent_id',
                    'transactions.recur_stopped_on',
                    'transactions.is_recurring',
                    'transactions.recur_interval',
                    'transactions.recur_interval_type',
                    'transactions.recur_repetitions',
                    'transactions.subscription_repeat_on'
                )->with(['subscription_invoices']);

            $permitted_locations = auth()->user()->permitted_locations();
            if ($permitted_locations != 'all') {
                $sells->whereIn('transactions.location_id', $permitted_locations);
            }

            if (!empty(request()->start_date) && !empty(request()->end_date)) {
                $start = request()->start_date;
                $end = request()->end_date;
                $sells->whereDate('transactions.transaction_date', '>=', $start)
                    ->whereDate('transactions.transaction_date', '<=', $end);
            }
            if (!empty(request()->contact_id)) {
                $sells->where('transactions.contact_id', request()->contact_id);
            }
            $datatable = Datatables::of($sells)
                ->addColumn(
                    'action',
                    function ($row) {
                        $html = '';

                        if ($row->is_recurring == 1 && auth()->user()->can('sell.update')) {
                            $link_text = !empty($row->recur_stopped_on) ? __('lang_v1.start_subscription') : __('lang_v1.stop_subscription');
                            $link_class = !empty($row->recur_stopped_on) ? 'btn-success' : 'btn-danger';

                            $html .= '<a href="' . action([\App\Http\Controllers\SellPosController::class, 'toggleRecurringInvoices'], [$row->id]) . '" class="toggle_recurring_invoice btn btn-xs ' . $link_class . '"><i class="fa fa-power-off"></i> ' . $link_text . '</a>';

                            if ($row->is_direct_sale == 0) {
                                $html .= '<a target="_blank" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary" href="' . action([\App\Http\Controllers\SellPosController::class, 'edit'], [$row->id]) . '"><i class="glyphicon glyphicon-edit"></i> ' . __('messages.edit') . '</a>';
                            } else {
                                $html .= '<a target="_blank" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary" href="' . action([\App\Http\Controllers\SellController::class, 'edit'], [$row->id]) . '"><i class="glyphicon glyphicon-edit"></i> ' . __('messages.edit') . '</a>';
                            }

                            if (auth()->user()->can('direct_sell.delete') || auth()->user()->can('sell.delete')) {
                                $html .= '&nbsp;<a href="' . action([\App\Http\Controllers\SellPosController::class, 'destroy'], [$row->id]) . '" class="delete-sale tw-dw-btn tw-dw-btn-outline tw-dw-btn-xs tw-dw-btn-error"><i class="fas fa-trash"></i> ' . __('messages.delete') . '</a>';
                            }
                        }

                        return $html;
                    }
                )
                ->removeColumn('id')
                ->editColumn('transaction_date', '{{@format_date($transaction_date)}}')
                ->editColumn('recur_interval', function ($row) {
                    $type = $row->recur_interval == 1 ? Str::singular(__('lang_v1.' . $row->recur_interval_type)) : __('lang_v1.' . $row->recur_interval_type);
                    $recur_interval = $row->recur_interval . $type;

                    if ($row->recur_interval_type == 'months' && !empty($row->subscription_repeat_on)) {
                        $recur_interval .= '<br><small class="text-muted">' .
                        __('lang_v1.repeat_on') . ': ' . str_ordinal($row->subscription_repeat_on);
                    }

                    return $recur_interval;
                })
                ->editColumn('recur_repetitions', function ($row) {
                    return !empty($row->recur_repetitions) ? $row->recur_repetitions : '-';
                })
                ->addColumn('subscription_invoices', function ($row) {
                    $invoices = [];
                    if (!empty($row->subscription_invoices)) {
                        $invoices = $row->subscription_invoices->pluck('invoice_no')->toArray();
                    }

                    $html = '';
                    $count = 0;
                    if (!empty($invoices)) {
                        $imploded_invoices = '<span class="label bg-info">' . implode('</span>, <span class="label bg-info">', $invoices) . '</span>';
                        $count = count($invoices);
                        $html .= '<small>' . $imploded_invoices . '</small>';
                    }
                    if ($count > 0) {
                        $html .= '<br><small class="text-muted">' .
                        __('sale.total') . ': ' . $count . '</small>';
                    }

                    return $html;
                })
                ->addColumn('last_generated', function ($row) {
                    if (!empty($row->subscription_invoices)) {
                        $last_generated_date = $row->subscription_invoices->max('created_at');
                    }

                    return !empty($last_generated_date) ? $last_generated_date->diffForHumans() : '';
                })
                ->addColumn('upcoming_invoice', function ($row) {
                    if (empty($row->recur_stopped_on)) {
                        $last_generated = !empty(count($row->subscription_invoices))?\Carbon::parse($row->subscription_invoices->max('transaction_date')) : \Carbon::parse($row->transaction_date);
                        $last_generated_string = $last_generated->format('Y-m-d');
                        $last_generated = \Carbon::parse($last_generated_string);

                        if ($row->recur_interval_type == 'days') {
                            $upcoming_invoice = $last_generated->addDays($row->recur_interval);
                        } elseif ($row->recur_interval_type == 'months') {
                            if (!empty($row->subscription_repeat_on)) {
                                $last_generated_string = $last_generated->format('Y-m');
                                $last_generated = \Carbon::parse($last_generated_string . '-' . $row->subscription_repeat_on);
                            }

                            $upcoming_invoice = $last_generated->addMonths($row->recur_interval);
                        } elseif ($row->recur_interval_type == 'years') {
                            $upcoming_invoice = $last_generated->addYears($row->recur_interval);
                        }
                    }

                    return !empty($upcoming_invoice) ? $this->transactionUtil->format_date($upcoming_invoice) : '';
                })
                ->rawColumns(['action', 'subscription_invoices', 'recur_interval'])
                ->make(true);

            return $datatable;
        }

        return view('sale_pos.subscriptions');
    }

    /**
     * Starts or stops a recurring invoice.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function toggleRecurringInvoices($id)
    {
        if (!auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');
            $transaction = Transaction::where('business_id', $business_id)
                ->where('type', 'sell')
                ->where('is_recurring', 1)
                ->findorfail($id);

            if (empty($transaction->recur_stopped_on)) {
                $transaction->recur_stopped_on = \Carbon::now();
            } else {
                $transaction->recur_stopped_on = null;
            }
            $transaction->save();

            $output = ['success' => 1,
                'msg' => trans('lang_v1.updated_success'),
            ];
        } catch (\Exception $e) {
            \Log::emergency('File:' . $e->getFile() . 'Line:' . $e->getLine() . 'Message:' . $e->getMessage());

            $output = ['success' => 0,
                'msg' => trans('messages.something_went_wrong'),
            ];
        }

        return $output;
    }

    public function getRewardDetails(Request $request)
    {
        if ($request->session()->get('business.enable_rp') != 1) {
            return '';
        }

        $business_id = request()->session()->get('user.business_id');

        $customer_id = $request->input('customer_id');

        $redeem_details = $this->transactionUtil->getRewardRedeemDetails($business_id, $customer_id);

        return json_encode($redeem_details);
    }

    public function placeOrdersApi(Request $request)
    {
        try {
            $api_token = $request->header('API-TOKEN');
            $api_settings = $this->moduleUtil->getApiSettings($api_token);

            $business_id = $api_settings->business_id;
            $location_id = $api_settings->location_id;

            $input = $request->only(['products', 'customer_id', 'addresses']);

            //check if all stocks are available
            $variation_ids = [];
            foreach ($input['products'] as $product_data) {
                $variation_ids[] = $product_data['variation_id'];
            }

            $variations_details = $this->getVariationsDetails($business_id, $location_id, $variation_ids);
            $is_valid = true;
            $error_messages = [];
            $sell_lines = [];
            $final_total = 0;
            foreach ($variations_details as $variation_details) {
                if ($variation_details->product->enable_stock == 1) {
                    if (empty($variation_details->variation_location_details[0]) || $variation_details->variation_location_details[0]->qty_available < $input['products'][$variation_details->id]['quantity']) {
                        $is_valid = false;
                        $error_messages[] = 'Only ' . $variation_details->variation_location_details[0]->qty_available . ' ' . $variation_details->product->unit->short_name . ' of ' . $input['products'][$variation_details->id]['product_name'] . ' available';
                    }
                }

                //Create product line array
                $sell_lines[] = [
                    'product_id' => $variation_details->product->id,
                    'unit_price_before_discount' => $variation_details->unit_price_inc_tax,
                    'unit_price' => $variation_details->unit_price_inc_tax,
                    'unit_price_inc_tax' => $variation_details->unit_price_inc_tax,
                    'variation_id' => $variation_details->id,
                    'quantity' => $input['products'][$variation_details->id]['quantity'],
                    'item_tax' => 0,
                    'enable_stock' => $variation_details->product->enable_stock,
                    'tax_id' => null,
                ];

                $final_total += ($input['products'][$variation_details->id]['quantity'] * $variation_details->unit_price_inc_tax);
            }

            if (!$is_valid) {
                return $this->respond([
                    'success' => false,
                    'error_messages' => $error_messages,
                ]);
            }

            $business = Business::find($business_id);
            $user_id = $business->owner_id;

            $business_data = [
                'id' => $business_id,
                'accounting_method' => $business->accounting_method,
                'location_id' => $location_id,
            ];

            $customer = Contact::where('business_id', $business_id)
                ->whereIn('type', ['customer', 'both'])
                ->find($input['customer_id']);

            $order_data = [
                'business_id' => $business_id,
                'location_id' => $location_id,
                'contact_id' => $input['customer_id'],
                'final_total' => $final_total,
                'created_by' => $user_id,
                'status' => 'final',
                'payment_status' => 'due',
                'additional_notes' => '',
                'transaction_date' => \Carbon::now(),
                'customer_group_id' => $customer->customer_group_id,
                'tax_rate_id' => null,
                'sale_note' => null,
                'commission_agent' => null,
                'order_addresses' => json_encode($input['addresses']),
                'products' => $sell_lines,
                'is_created_from_api' => 1,
                'discount_type' => 'fixed',
                'discount_amount' => 0,
            ];

            $invoice_total = [
                'total_before_tax' => $final_total,
                'tax' => 0,
            ];

            DB::beginTransaction();

            $transaction = $this->transactionUtil->createSellTransaction($business_id, $order_data, $invoice_total, $user_id, false);

            //Create sell lines
            $this->transactionUtil->createOrUpdateSellLines($transaction, $order_data['products'], $order_data['location_id'], false, null, [], false);

            //update product stock
            foreach ($order_data['products'] as $product) {
                if ($product['enable_stock']) {
                    $this->productUtil->decreaseProductQuantity(
                        $product['product_id'],
                        $product['variation_id'],
                        $order_data['location_id'],
                        $product['quantity']
                    );
                }
            }

            $this->transactionUtil->mapPurchaseSell($business_data, $transaction->sell_lines, 'purchase');
            //Auto send notification
            $this->notificationUtil->autoSendNotification($business_id, 'new_sale', $transaction, $transaction->contact);
           // Dispatch event so accounting listeners can process the finalized sale
           SellCreatedOrModified::dispatch($transaction->fresh());

           // Immediate reconciliation: verify accounting postings were created
           $reconcileResult = $this->sellPostingAuditService->reconcileTransaction($transaction->fresh());
           if (!empty($reconcileResult['attempted'])) {
               \Log::info('Immediate sell posting reconciliation executed after convertToInvoice.', [
                   'transaction_id' => $transaction->id,
                   'fixed' => (bool) ($reconcileResult['fixed'] ?? false),
                   'still_missing' => (bool) ($reconcileResult['still_missing'] ?? false),
               ]);
           }


            DB::commit();

            $receipt = $this->receiptContent(
                $business_id,
                $transaction->location_id,
                $transaction->id,
                null,
                false,
                true,
                null,
                false,
                null,
                true
            );

            $output = [
                'success' => 1,
                'transaction' => $transaction,
                'receipt' => $receipt,
            ];
        } catch (\Exception $e) {
            DB::rollBack();

            \Log::emergency('File:' . $e->getFile() . 'Line:' . $e->getLine() . 'Message:' . $e->getMessage());
            $msg = trans('messages.something_went_wrong');

            if (get_class($e) == \App\Exceptions\PurchaseSellMismatch::class) {
                $msg = $e->getMessage();
            }

            if (get_class($e) == \App\Exceptions\AdvanceBalanceNotAvailable::class) {
                $msg = $e->getMessage();
            }

            $output = ['success' => 0,
                'error_messages' => [$msg],
            ];
        }

        return $this->respond($output);
    }

    private function getVariationsDetails($business_id, $location_id, $variation_ids)
    {
        $variation_details = Variation::whereIn('id', $variation_ids)
            ->with([
                'product' => function ($q) use ($business_id) {
                    $q->where('business_id', $business_id);
                },
                'product.unit',
                'variation_location_details' => function ($q) use ($location_id) {
                    $q->where('location_id', $location_id);
                },
            ])->get();

        return $variation_details;
    }

    public function getTypesOfServiceDetails(Request $request)
    {
        $location_id = $request->input('location_id');
        $types_of_service_id = $request->input('types_of_service_id');

        $business_id = $request->session()->get('user.business_id');

        $types_of_service = TypesOfService::where('business_id', $business_id)
            ->where('id', $types_of_service_id)
            ->first();

        $price_group_id = !empty($types_of_service->location_price_group[$location_id])
        ? $types_of_service->location_price_group[$location_id] : '';
        $price_group_name = '';

        if (!empty($price_group_id)) {
            $price_group = SellingPriceGroup::find($price_group_id);
            $price_group_name = $price_group->name;
        }

        $modal_html = view('types_of_service.pos_form_modal')
            ->with(compact('types_of_service'))->render();

        return $this->respond([
            'price_group_id' => $price_group_id,
            'packing_charge' => $types_of_service->packing_charge,
            'packing_charge_type' => $types_of_service->packing_charge_type,
            'modal_html' => $modal_html,
            'price_group_name' => $price_group_name,
        ]);
    }

    private function __getwarranties()
    {
        $business_id = session()->get('user.business_id');
        $common_settings = session()->get('business.common_settings');
        $is_warranty_enabled = !empty($common_settings['enable_product_warranty']) ? true : false;
        $warranties = $is_warranty_enabled ? Warranty::forDropdown($business_id) : [];

        return $warranties;
    }

    /**
     * Parse the weighing barcode.
     *
     * @return array
     */
    private function __parseWeighingBarcode($scale_barcode)
    {
        $business_id = session()->get('user.business_id');

        $scale_setting = Business::findOrFail($business_id)->weighing_scale_setting ?? [];

        if (preg_match('/^[0-9]{13}$/D', $scale_barcode) || ! empty($scale_setting['quantity_length_includes_decimals'])) {
            try {
                $parsed = app(\App\Services\WeighingScaleBarcode::class)->parse($scale_barcode, $scale_setting);
            } catch (\Illuminate\Validation\ValidationException $exception) {
                return ['success' => false, 'msg' => $exception->validator->errors()->first()];
            }
            $sku = $parsed['sku'];
            $result = $this->productUtil->filterProduct($business_id, $sku, null, false, null, [], ['sub_sku'], false, 'exact');
            if ($result->isEmpty() && $parsed['unpadded_sku'] !== $sku) {
                $sku = $parsed['unpadded_sku'];
                $result = $this->productUtil->filterProduct($business_id, $sku, null, false, null, [], ['sub_sku'], false, 'exact');
            }
            if ($result->count() !== 1) {
                return ['success' => false, 'msg' => $result->isEmpty()
                    ? __('lang_v1.sku_not_match', ['sku' => $sku]) : __('lang_v1.weighing_scan_ambiguous')];
            }

            $product = Product::findOrFail($result->first()->product_id);
            $parsed = app(\App\Services\WeighingScaleBarcode::class)->parse(
                $scale_barcode, $scale_setting, (bool) $product->unit->allow_decimal
            );

            return ['success' => true, 'variation_id' => $result->first()->variation_id, 'qty' => $parsed['quantity']];
        }

        $error_msg = trans('messages.something_went_wrong');

        //Check for prefix.
        if ((strlen($scale_setting['label_prefix']) == 0) || Str::startsWith($scale_barcode, $scale_setting['label_prefix'])) {
            $scale_barcode = substr($scale_barcode, strlen($scale_setting['label_prefix']));

            //Get product sku, trim left side 0
            $sku = ltrim(substr($scale_barcode, 0, $scale_setting['product_sku_length'] + 1), '0');

            //Get quantity integer
            $qty_int = substr($scale_barcode, $scale_setting['product_sku_length'] + 1, $scale_setting['qty_length'] + 1);

            //Get quantity decimal
            $qty_decimal = '0.' . substr($scale_barcode, $scale_setting['product_sku_length'] + $scale_setting['qty_length'] + 2, $scale_setting['qty_length_decimal'] + 1);

            $qty = (float) $qty_int + (float) $qty_decimal;

            //Find the variation id
            $result = $this->productUtil->filterProduct($business_id, $sku, null, false, null, [], ['sub_sku'], false, 'exact')->first();

            if (!empty($result)) {
                return ['variation_id' => $result->variation_id,
                    'qty' => $qty,
                    'success' => true,
                ];
            } else {
                $error_msg = trans('lang_v1.sku_not_match', ['sku' => $sku]);
            }
        } else {
            $error_msg = trans('lang_v1.prefix_did_not_match');
        }

        return [
            'success' => false,
            'msg' => $error_msg,
        ];
    }

    public function getFeaturedProducts($id)
    {
        $location = BusinessLocation::findOrFail($id);
        $featured_products = $location->getFeaturedProducts();

        if (!empty($featured_products)) {
            return view('sale_pos.partials.featured_products')->with(compact('featured_products'));
        } else {
            return '';
        }
    }

    /**
     * Converts drafts and quotations to invoice
     */
    public function convertToInvoice($id)
    {
        if (!auth()->user()->can('sell.create') && !auth()->user()->can('direct_sell.access')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');

            $transaction = Transaction::with(['sell_lines',
                'sell_lines.product',
                'sell_lines.variations',
                'contact'])
                ->where('business_id', $business_id)
                ->where('status', 'draft')
                ->findOrFail($id);

            $transaction_before = $transaction->replicate();
            $is_direct_sale = $transaction->is_direct_sale;
            //Check Customer credit limit
            $data = [
                'final_total' => $transaction->final_total,
                'contact_id' => $transaction->contact_id,
                'status' => 'final',
            ];
            $is_credit_limit_exeeded = $this->transactionUtil->isCustomerCreditLimitExeeded($data, $id);

            if ($is_credit_limit_exeeded !== false) {
                $credit_limit_amount = $this->transactionUtil->num_f($is_credit_limit_exeeded, true);
                $output = ['success' => 0,
                    'msg' => __('lang_v1.cutomer_credit_limit_exeeded', ['credit_limit' => $credit_limit_amount]),
                ];

                return redirect()
                    ->back()
                    ->with('status', $output);
            }

            DB::beginTransaction();
            //Check if there is a open register, if no then redirect to Create Register screen.
            if (!$is_direct_sale && $this->cashRegisterUtil->countOpenedRegister() == 0) {
                return redirect()->action([\App\Http\Controllers\CashRegisterController::class, 'create']);
            }

            $invoice_no = $this->transactionUtil->getInvoiceNumber($business_id, 'final', $transaction->location_id);

            $transaction->invoice_no = $invoice_no;
            $transaction->transaction_date = \Carbon::now();
            $transaction->status = 'final';
            $transaction->sub_status = null;
            $transaction->is_quotation = 0;
            $transaction->save();

            //update product stock
            foreach ($transaction->sell_lines as $sell_line) {
                $decrease_qty = $sell_line->quantity;

                if ($sell_line->product->enable_stock == 1) {
                    $this->productUtil->decreaseProductQuantity(
                        $sell_line->product_id,
                        $sell_line->variation_id,
                        $transaction->location_id,
                        $decrease_qty
                    );
                }

                if ($sell_line->product->type == 'combo') {
                    //Decrease quantity of combo as well.
                    $combo_variations = $sell_line->variations->combo_variations;

                    foreach ($combo_variations as $key => $value) {
                        $base_unit_multiplier = 1;

                        if (!empty($value['unit_id'])) {
                            $unit = Unit::find($value['unit_id']);
                            $base_unit_multiplier = !empty($unit->base_unit_multiplier) ? $unit->base_unit_multiplier : $base_unit_multiplier;
                        }

                        $combo_variations[$key]['product_id'] = $sell_line->product_id;
                        $combo_variations[$key]['product_id'] = $sell_line->product_id;
                        $combo_variations[$key]['quantity'] = $value['quantity'] * $decrease_qty * $base_unit_multiplier;
                    }
                    $this->productUtil
                        ->decreaseProductQuantityCombo(
                            $combo_variations,
                            $transaction->location_id
                        );
                }
            }

            //Update payment status
            $this->transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);

            $business_details = $this->businessUtil->getDetails($business_id);
            $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);

            $business = ['id' => $business_id,
                'accounting_method' => request()->session()->get('business.accounting_method'),
                'location_id' => $transaction->location_id,
                'pos_settings' => $pos_settings,
            ];

            try {
                $this->transactionUtil->mapPurchaseSell($business, $transaction->sell_lines, 'purchase');
            } catch (\Exception $e) {
                \Log::emergency('File:' . $e->getFile() . 'Line:' . $e->getLine() . 'Message:' . $e->getMessage());
                $msg = trans('messages.something_went_wrong');

                if (get_class($e) == \App\Exceptions\PurchaseSellMismatch::class) {
                    $msg = $e->getMessage();
                }

                if (get_class($e) == \App\Exceptions\AdvanceBalanceNotAvailable::class) {
                    $msg = $e->getMessage();
                }

                $output = ['success' => 0,
                    'msg' => $msg,
                ];

                return redirect()
                    ->action([\App\Http\Controllers\SellController::class, 'index'])
                    ->with('status', $output);
            }

            //Auto send notification
            $this->notificationUtil->autoSendNotification($business_id, 'new_sale', $transaction, $transaction->contact);

            $this->transactionUtil->activityLog($transaction, 'edited', $transaction_before);

            DB::commit();

            $output = ['success' => 1, 'msg' => __('lang_v1.converted_to_invoice_successfully', ['invoice_no' => $transaction->invoice_no])];
        } catch (Exception $e) {
            DB::rollBack();
            \Log::emergency('File:' . $e->getFile() . 'Line:' . $e->getLine() . 'Message:' . $e->getMessage());
            $msg = trans('messages.something_went_wrong');

            if (get_class($e) == \App\Exceptions\PurchaseSellMismatch::class) {
                $msg = $e->getMessage();
            }

            if (get_class($e) == \App\Exceptions\AdvanceBalanceNotAvailable::class) {
                $msg = $e->getMessage();
            }

            $output = ['success' => 0,
                'msg' => $msg,
            ];
        }

        return redirect()
            ->action([\App\Http\Controllers\SellController::class, 'index'])
            ->with('status', $output);
    }

    /**
     * Converts drafts and quotations to invoice
     */
    public function convertToProforma($id)
    {
        if (!auth()->user()->can('sell.create') && !auth()->user()->can('direct_sell.access')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');

            $transaction = Transaction::where('business_id', $business_id)
                ->where('status', 'draft')
                ->findOrFail($id);

            $transaction_before = $transaction->replicate();

            $transaction->sub_status = 'proforma';
            $transaction->save();

            $this->transactionUtil->activityLog($transaction, 'edited', $transaction_before);

            $output = ['success' => 1, 'msg' => __('lang_v1.converted_to_proforma_successfully')];
        } catch (Exception $e) {
            \Log::emergency('File:' . $e->getFile() . 'Line:' . $e->getLine() . 'Message:' . $e->getMessage());

            $output = ['success' => 0,
                'msg' => trans('messages.something_went_wrong'),
            ];
        }

        return $output;
    }

    /**
     * Copy quotation
     *
     */
    public function copyQuotation($id)
    {
        if (!auth()->user()->can('quotation.update')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');

            $transaction = Transaction::where('business_id', $business_id)
                ->where('sub_status', 'quotation')
                ->findOrFail($id);

            DB::beginTransaction();
            $quotation = $transaction->replicate();

            $quotation->transaction_date = \Carbon::now()->format('Y-m-d H:i:s');
            $quotation->invoice_no = $this->transactionUtil->getInvoiceNumber($business_id, 'draft',
                $transaction->location_id);
            $quotation->save();

            $sell_lines = TransactionSellLine::where('transaction_id', $transaction->id)->get();
            $new_sell_lines = [];
            foreach ($sell_lines as $sell_line) {
                $sl = $sell_line->replicate();
                $sl->transaction_id = $quotation->id;

                $new_sell_lines[] = $sl;
            }

            $quotation->sell_lines()->saveMany($new_sell_lines);

            DB::commit();

            $output = ['success' => 1, 'msg' => __('lang_v1.converted_to_proforma_successfully')];

        } catch (Exception $e) {
            DB::rollBack();

            \Log::emergency("File:" . $e->getFile() . "Line:" . $e->getLine() . "Message:" . $e->getMessage());

            $output = ['success' => 0,
                'msg' => trans("messages.something_went_wrong"),
            ];
        }

        return redirect()->action([\App\Http\Controllers\SellController::class, 'getQuotations']);
    }

    /**
     * download pdf for given transaction
     */
    public function downloadPdf($id)
    {
        if (!(config('constants.enable_download_pdf') && auth()->user()->can('print_invoice'))) {
            abort(403, 'Unauthorized action.');
        }

        $user = auth()->user();
        $isAdmin = $user->role === 'admin';
        
        // Verify access: Admin can view all, regular users only their own business transactions
        if (!$isAdmin) {
            $business_id = request()->session()->get('user.business_id');
            $transaction = Transaction::where('id', $id)->first();
            
            if (!$transaction || $transaction->business_id != $business_id) {
                abort(403, 'Unauthorized action.');
            }
        }

        $business_id = $isAdmin ? Transaction::find($id)->business_id : request()->session()->get('user.business_id');

        $receipt_contents = $this->transactionUtil->getPdfContentsForGivenTransaction($business_id, $id);
        $receipt_details = $receipt_contents['receipt_details'];
        $location_details = $receipt_contents['location_details'];
        $is_email_attachment = false;

        $blade_file = 'download_pdf';
        if (!empty($receipt_details->is_export)) {
            $blade_file = 'download_export_pdf';
        }

        //Generate pdf
        $body = view('sale_pos.receipts.' . $blade_file)
            ->with(compact('receipt_details', 'location_details', 'is_email_attachment'))
            ->render();

        $mpdf = new \Mpdf\Mpdf(['tempDir' => public_path('uploads/temp'),
            'mode' => 'utf-8',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'autoVietnamese' => true,
            'autoArabic' => true,
            'margin_top' => 8,
            'margin_bottom' => 8,
            'format' => 'A4',
        ]);

        $mpdf->useSubstitutions = true;
        $mpdf->SetWatermarkText($receipt_details->business_name, 0.1);
        $mpdf->showWatermarkText = true;
        $mpdf->SetTitle('INVOICE-' . $receipt_details->invoice_no . '.pdf');
        $mpdf->WriteHTML($body);
        $mpdf->Output('INVOICE-' . $receipt_details->invoice_no . '.pdf', 'I');
    }

    /**
     * download pdf for given quotation
     */
    public function downloadQuotationPdf($id)
    {
        if (!(config('constants.enable_download_pdf'))) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $sub_status = !empty(request()->input('sub_status')) ? request()->input('sub_status') : '';
        $receipt_contents = $this->transactionUtil->getPdfContentsForGivenTransaction($business_id, $id);
        $receipt_details = $receipt_contents['receipt_details'];
        $location_details = $receipt_contents['location_details'];

        //Generate pdf
        $body = view('sale_pos.receipts.download_quotation_pdf')
            ->with(compact('receipt_details', 'location_details', 'sub_status'))
            ->render();
        $pdf_name = (!empty($sub_status) && $sub_status == 'proforma') ? __('lang_v1.proforma_invoice') : 'QUOTATION';
        $mpdf = new \Mpdf\Mpdf(['tempDir' => public_path('uploads/temp'),
            'mode' => 'utf-8',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'autoVietnamese' => true,
            'autoArabic' => true,
            'margin_top' => 8,
            'margin_bottom' => 8,
            'format' => 'A4',
        ]);

        $mpdf->useSubstitutions = true;
        $mpdf->SetWatermarkText($receipt_details->business_name, 0.1);
        $mpdf->showWatermarkText = true;
        $mpdf->SetTitle($pdf_name . '-' . $receipt_details->invoice_no . '.pdf');
        $mpdf->WriteHTML($body);
        $mpdf->Output($pdf_name . '-' . $receipt_details->invoice_no . '.pdf', 'I');
    }

    /**
     * download pdf for given shipment
     */
    public function downloadPackingListPdf($id)
    {
        if (!(config('constants.enable_download_pdf'))) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        $receipt_contents = $this->transactionUtil->getPdfContentsForGivenTransaction($business_id, $id);
        $receipt_details = $receipt_contents['receipt_details'];
        $location_details = $receipt_contents['location_details'];

        //Generate pdf
        $body = view('sale_pos.receipts.download_packing_list_pdf')
            ->with(compact('receipt_details', 'location_details'))
            ->render();

        $mpdf = new \Mpdf\Mpdf(['tempDir' => public_path('uploads/temp'),
            'mode' => 'utf-8',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'autoVietnamese' => true,
            'autoArabic' => true,
            'margin_top' => 8,
            'margin_bottom' => 8,
            'format' => 'A4',
        ]);

        $mpdf->useSubstitutions = true;
        $mpdf->SetWatermarkText($receipt_details->business_name, 0.1);
        $mpdf->showWatermarkText = true;
        $mpdf->SetTitle('PACKINGSLIP-' . $receipt_details->invoice_no . '.pdf');
        $mpdf->WriteHTML($body);
        $mpdf->Output('PACKINGSLIP-' . $receipt_details->invoice_no . '.pdf', 'I');
    }

    public function showServiceStaffAvailibility()
    {
        $location_id = request()->input('location_id');
        $business_id = request()->session()->get('user.business_id');

        $service_staffs = $this->productUtil->getServiceStaff($business_id, $location_id);

        return view('sale_pos.partials.service_staff_availability_modal')
            ->with(compact('service_staffs'));
    }

    public function pauseResumeServiceStaffTimer($user_id)
    {
        $service_staff = User::find($user_id);
        if (empty($service_staff->paused_at)) {
            $service_staff->paused_at = \Carbon::now();
        } else {
            //add diff to available_at
            $mins = \Carbon::now()->diffInMinutes(\Carbon::parse($service_staff->paused_at));
            $service_staff->available_at = \Carbon::parse($service_staff->available_at)->addMinutes($mins);
            $service_staff->paused_at = null;
        }

        $service_staff->save();

        return ['paused_at' => $service_staff->paused_at];
    }

    public function markAsAvailable($user_id)
    {
        $service_staff = User::where('id', $user_id)
            ->update(['paused_at' => null, 'available_at' => null]);

        return ['success' => true];
    }

    public function validateInvoiceToServiceStaffReplacement($invoice_no)
    {

        $business_id = request()->session()->get('user.business_id');
        $transaction = Transaction::where('business_id', $business_id)
            ->where('invoice_no', $invoice_no);

        $transaction = $transaction->first();

        if (empty($transaction)) {
            return ['success' => 0,
                'msg' => trans('lang_v1.sell_not_found'),
            ];
        }

        $location_id = $transaction->location_id;

        $sell_details = TransactionSellLine::join(
            'products AS p',
            'transaction_sell_lines.product_id',
            '=',
            'p.id'
        )
            ->join(
                'variations AS variations',
                'transaction_sell_lines.variation_id',
                '=',
                'variations.id'
            )
            ->join(
                'product_variations AS pv',
                'variations.product_variation_id',
                '=',
                'pv.id'
            )
            ->leftjoin('variation_location_details AS vld', function ($join) use ($location_id) {
                $join->on('variations.id', '=', 'vld.variation_id')
                    ->where('vld.location_id', '=', $location_id);
            })
            ->leftjoin('units', 'units.id', '=', 'p.unit_id')
            ->leftjoin('units as u', 'p.secondary_unit_id', '=', 'u.id')
            ->where('transaction_sell_lines.transaction_id', $transaction->id)
            ->select(
                DB::raw("IF(pv.is_dummy = 0, CONCAT(p.name, ' (', pv.name, ':',variations.name, ')'), p.name) AS product_name"),
                'variations.sub_sku',
                'transaction_sell_lines.id',
                'transaction_sell_lines.res_service_staff_id',
            )
            ->get();

        $enabled_modules = $this->transactionUtil->allModulesEnabled();

        $business_details = $this->businessUtil->getDetails($business_id);

        $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);

        $waiters = [];

        if ($this->productUtil->isModuleEnabled('service_staff') && !empty($pos_settings['inline_service_staff'])) {
            $waiters_enabled = true;
            $waiters = $this->productUtil->serviceStaffDropdown($business_id, $location_id);
        }

        if ($transaction) {
            return ['success' => 1,
                'msg' => view('sale_pos.partials.service_staff_replacement_modal', compact('transaction', 'sell_details', 'waiters', 'enabled_modules', 'pos_settings'))->render(),
            ];
        }

    }

    public function change_service_staff($id, Request $request)
    {
        if (request()->ajax()) {
            try {
                $business_id = request()->session()->get('user.business_id');

                $transaction = Transaction::where('business_id', $business_id)
                    ->where('id', $id)->findOrFail($id);

                DB::beginTransaction();

                $transaction->res_waiter_id = $request->res_waiter_id;

                $transaction->update();

                if ($request->sell_details) {
                    foreach ($request->sell_details as $sell) {

                        TransactionSellLine::where('id', $sell['id'])->update([
                            'res_service_staff_id' => $sell['res_service_staff_id'],
                        ]);
                    }
                }

                DB::commit();

                $output = ['success' => 1,
                    'msg' => __('lang_v1.updated_success'),
                ];

            } catch (\Exception $e) {
                DB::rollBack();
                \Log::emergency('File:' . $e->getFile() . 'Line:' . $e->getLine() . 'Message:' . $e->getMessage());
                $output = ['success' => 0,
                    'msg' => __('messages.something_went_wrong'),
                ];
            }

            return $output;

        }
    }
}
