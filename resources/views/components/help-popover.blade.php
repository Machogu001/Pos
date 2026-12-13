@props(['label'])
<button type="button" class="btn btn-link btn-sm p-0 text-info help-popover-trigger no-print"
    aria-label="{{ $label }}" data-container="body" data-toggle="popover" data-placement="auto bottom"
    data-content="{!! e((string) $slot) !!}" data-html="true" data-trigger="hover focus"><i class="fas fa-info-circle" aria-hidden="true"></i></button>
