@if(!empty($bc_branch_routing))
    @php
        $bcRoutingData = [
            'locations' => $bc_branch_locations,
            'attributes' => $bl_attributes,
            'fallbackId' => (string) ($default_location->id ?? ''),
            'fallbackName' => $default_location->name ?? '',
            'defaultCustomerLocation' => $walk_in_customer['bc_location_code'] ?? '',
        ];
    @endphp
    <script type="application/json" id="bc-branch-routing">@json($bcRoutingData)</script>
    <div class="alert alert-info" id="bc-sale-branch-label" aria-live="polite"></div>
@endif
