<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\PosC2bParent;
use App\PosC2bParentConfirmation;
use App\PosC2bParentMapping;
use App\Services\PosC2bParentReceiptService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PosC2bParentController extends Controller
{
    public function index(Request $request)
    {
        $businessId = $this->businessId($request);
        abort_unless(Schema::hasTable('pos_c2b_parents'), 503, __('payment.c2b_setup_migration_required'));
        $parents = PosC2bParent::where('business_id', $businessId)
            ->with('mappings.location')->orderBy('name')->get();
        $locations = $this->locations($request, $businessId)->orderBy('name')->get();
        $confirmations = PosC2bParentConfirmation::whereIn('parent_id', $parents->modelKeys())
            ->where('status', 'held')->with('parent')->orderByDesc('paid_at')->get();

        return view('business.pos_c2b_parents', compact('parents', 'locations', 'confirmations'));
    }

    public function store(Request $request)
    {
        $businessId = $this->businessId($request);
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'shortcode' => ['required', 'regex:/^[0-9]{5,20}$/', Rule::unique('pos_c2b_parents', 'shortcode')],
            'consumer_key' => 'required|string|max:255',
            'consumer_secret' => 'required|string|max:255',
        ]);
        PosC2bParent::create($data + ['business_id' => $businessId]);

        return redirect()->route('business.pos-c2b-parents.index')->with('status', [
            'success' => 1, 'msg' => __('payment.c2b_parent_saved'),
        ]);
    }

    public function credentials(Request $request, PosC2bParent $parent)
    {
        $this->authorizeParent($request, $parent);
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'consumer_key' => 'nullable|string|max:255',
            'consumer_secret' => 'nullable|string|max:255',
        ]);
        foreach (['consumer_key', 'consumer_secret'] as $field) {
            if (empty($data[$field])) {
                unset($data[$field]);
            }
        }
        $parent->update($data);

        return back()->with('status', ['success' => 1, 'msg' => __('payment.c2b_parent_saved')]);
    }

    public function map(Request $request, PosC2bParent $parent)
    {
        $this->authorizeParent($request, $parent);
        $data = $request->validate([
            'location_id' => 'required|integer',
            'shortcode' => [
                'required', 'regex:/^[0-9]{5,20}$/',
                Rule::unique('pos_c2b_parent_mappings', 'shortcode')->where('parent_id', $parent->id),
            ],
        ]);
        if ($data['shortcode'] === $parent->shortcode) {
            throw ValidationException::withMessages(['shortcode' => __('payment.c2b_parent_shortcode_ambiguous')]);
        }
        DB::transaction(function () use ($request, $parent, $data) {
            $parent = PosC2bParent::whereKey($parent->id)->lockForUpdate()->firstOrFail();
            $this->authorizeParent($request, $parent);
            $this->locations($request, $parent->business_id)->where('is_active', true)->findOrFail($data['location_id']);
            $parent->mappings()->create($data);
        });

        return back()->with('status', ['success' => 1, 'msg' => __('payment.c2b_mapping_saved')]);
    }

    public function deleteMapping(Request $request, PosC2bParent $parent, PosC2bParentMapping $mapping)
    {
        $this->authorizeParent($request, $parent);
        abort_unless((int) $mapping->parent_id === (int) $parent->id, 404);
        $this->locations($request, $parent->business_id)->findOrFail($mapping->location_id);
        $mapping->delete();

        return back()->with('status', ['success' => 1, 'msg' => __('payment.c2b_mapping_removed')]);
    }

    public function destroy(Request $request, PosC2bParent $parent)
    {
        $this->authorizeParent($request, $parent);
        DB::transaction(function () use ($request, $parent) {
            $parent = PosC2bParent::whereKey($parent->id)->lockForUpdate()->firstOrFail();
            $this->authorizeParent($request, $parent);
            $permitted = $request->user()->permitted_locations();
            if ($permitted !== 'all' && $parent->mappings()->whereNotIn('location_id', $permitted)->exists()) {
                throw ValidationException::withMessages(['parent' => __('payment.c2b_parent_delete_branch_access')]);
            }
            if (PosC2bParentConfirmation::where('parent_id', $parent->id)->exists()) {
                throw ValidationException::withMessages(['parent' => __('payment.c2b_parent_delete_history')]);
            }
            $parent->mappings()->delete();
            $parent->delete();
        });
        Log::info('Parent C2B account deleted.', ['parent_id' => $parent->id, 'user_id' => $request->user()->id]);

        return redirect()->route('business.pos-c2b-parents.index')->with('status', [
            'success' => 1, 'msg' => __('payment.c2b_parent_deleted'),
        ]);
    }

    public function register(Request $request, PosC2bParent $parent)
    {
        $this->authorizeParent($request, $parent);
        $validation = URL::signedRoute('pos.c2b.parent.validation', ['parent' => $parent->id]);
        $confirmation = URL::signedRoute('pos.c2b.parent.confirmation', ['parent' => $parent->id]);
        if (! str_starts_with($validation, 'https://') || ! str_starts_with($confirmation, 'https://')) {
            throw ValidationException::withMessages(['registration' => __('payment.c2b_https_required')]);
        }
        try {
            DB::transaction(function () use ($request, $parent, $validation, $confirmation) {
                $parent = PosC2bParent::whereKey($parent->id)->lockForUpdate()->firstOrFail();
                $this->authorizeParent($request, $parent);
                $controller = app(MpesaController::class);
                $controller->setC2bCredentials($parent->consumer_key, $parent->consumer_secret, $parent->shortcode);
                $controller->registerC2bUrls($parent->shortcode, $validation, $confirmation);
                $parent->update(['registered_at' => now()]);
            });
        } catch (ConnectionException | RequestException $exception) {
            $context = ['parent_id' => $parent->id, 'exception' => get_class($exception)];
            if ($exception instanceof RequestException) {
                $context['status'] = $exception->response->status();
                $context += app(\App\Services\SafaricomErrorContext::class)->fromResponse($exception->response);
            }
            Log::warning('Safaricom parent C2B registration failed.', $context);
            throw ValidationException::withMessages(['registration' => __('payment.c2b_registration_failed')]);
        } catch (\RuntimeException $exception) {
            Log::warning('Safaricom did not confirm parent C2B registration.', ['parent_id' => $parent->id]);
            throw ValidationException::withMessages(['registration' => __('payment.c2b_parent_registration_unconfirmed')]);
        }
        return back()->with('status', ['success' => 1, 'msg' => __('payment.c2b_parent_registered')]);
    }

    public function validateIncoming(Request $request, PosC2bParent $parent)
    {
        $this->incomingData($request);

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    public function confirmIncoming(Request $request, PosC2bParent $parent, PosC2bParentReceiptService $service)
    {
        $service->confirm($parent, $this->incomingData($request));

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Received']);
    }

    public function assign(Request $request, PosC2bParentConfirmation $confirmation, PosC2bParentReceiptService $service)
    {
        $parent = $confirmation->parent;
        $this->authorizeParent($request, $parent);
        $data = $request->validate(['location_id' => 'required|integer']);
        $location = $this->locations($request, $parent->business_id)
            ->where('is_active', true)->findOrFail($data['location_id']);
        $service->assign($confirmation, $location, $request->user()->id);

        return back()->with('status', ['success' => 1, 'msg' => __('payment.c2b_parent_assigned')]);
    }

    private function incomingData(Request $request): array
    {
        return $request->validate([
            'TransID' => ['required', 'regex:/^[A-Z0-9]{5,20}$/'],
            'TransAmount' => ['required', 'numeric', 'min:0.01', 'max:99999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'BusinessShortCode' => ['required', 'regex:/^[0-9]{5,20}$/'],
            'TransTime' => 'required|date_format:YmdHis',
            'MSISDN' => 'nullable|string|max:255',
            'FirstName' => 'nullable|string|max:80',
            'MiddleName' => 'nullable|string|max:80',
            'LastName' => 'nullable|string|max:80',
        ]);
    }

    private function businessId(Request $request): int
    {
        abort_unless($request->user()->can('business_settings.access'), 403);
        $businessId = (int) $request->session()->get('user.business_id');
        abort_unless($businessId && (int) $request->user()->business_id === $businessId, 403);

        return $businessId;
    }

    private function authorizeParent(Request $request, PosC2bParent $parent): void
    {
        abort_unless((int) $parent->business_id === $this->businessId($request), 403);
    }

    private function locations(Request $request, int $businessId)
    {
        $query = BusinessLocation::where('business_id', $businessId);
        $permitted = $request->user()->permitted_locations();
        if ($permitted !== 'all') {
            $query->whereIn('id', $permitted);
        }

        return $query;
    }
}
