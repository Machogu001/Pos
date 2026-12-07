<script>window.posPreviousSwal = window.swal;</script>
<script src="{{ asset('js/sweetalert2.min.js?v=' . $asset_v) }}"></script>
<script>window.swal = window.posPreviousSwal; delete window.posPreviousSwal;</script>
<script src="{{ asset('js/pos-supervisor.js?v=' . filemtime(public_path('js/pos-supervisor.js'))) }}"></script>
