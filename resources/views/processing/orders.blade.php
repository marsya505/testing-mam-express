@extends('Layouts.processing')

@section('title', 'Order List - Mam Express')
@section('breadcrumb', 'Order list')

@section('content')
    <div class="page-head">
        <div>
            <h1>Order list</h1>
            <p class="muted">Active orders, oldest first. Update the ones in your step, or scan baskets in Work session.</p>
        </div>
        <a href="{{ route('processing.work-session') }}" class="btn-outline btn-sm">
            <x-icon name="scan-line" :size="15" /> Work session
        </a>
    </div>

    @unless ($shift['started'])
        <div class="info-box ol-notice">
            <x-icon name="lock" :size="18" />
            <div>
                <strong>Your shift has not started.</strong><br>
                <span class="small">You can browse orders, but updating a status needs an active shift.
                    <a href="{{ route('processing.home') }}" class="ol-link">Go to Home to start work</a>.</span>
            </div>
        </div>
    @endunless

    <div class="ol-alert" id="ol-alert" role="status" hidden></div>

    <div class="ol-stats">
        <button type="button" class="ol-stat is-active" data-filter="">
            <span class="muted">Active</span><strong>{{ $counts['all'] }}</strong>
        </button>
        <button type="button" class="ol-stat" data-filter="antre_cuci">
            <span class="muted">{{ $statuses['antre_cuci'] }}</span><strong>{{ $counts['queued'] }}</strong>
        </button>
        <button type="button" class="ol-stat" data-filter="diproses">
            <span class="muted">{{ $statuses['diproses'] }}</span><strong>{{ $counts['processing'] }}</strong>
        </button>
        <button type="button" class="ol-stat" data-filter="dikemas_siap_diambil">
            <span class="muted">Packed</span><strong>{{ $counts['ready'] }}</strong>
        </button>
        <button type="button" class="ol-stat ol-stat-warn" data-filter="overdue">
            <span class="muted">Overdue</span><strong>{{ $counts['overdue'] }}</strong>
        </button>
    </div>

    <div class="ol-toolbar">
        <div class="ol-search">
            <x-icon name="search" :size="16" />
            <input type="search" id="order-search" placeholder="Search by order code or customer" autocomplete="off">
        </div>
    </div>

    <div class="ol-card">
        <table class="ol-table">
            <thead>
                <tr>
                    <th>Order</th>
                    <th>Customer</th>
                    <th>Service</th>
                    <th>Weight</th>
                    <th>Due</th>
                    <th>Status</th>
                    <th class="ol-col-action">Action</th>
                </tr>
            </thead>
            <tbody id="order-rows"
                data-update-url="{{ route('processing.work-session.update') }}"
                data-csrf="{{ csrf_token() }}"
                data-packed-label="{{ $statuses['dikemas_siap_diambil'] }}">
                @foreach ($orders as $order)
                    <tr data-code="{{ $order['code'] }}" data-status="{{ $order['status'] }}"
                        data-overdue="{{ $order['overdue'] ? '1' : '0' }}"
                        data-search="{{ strtolower($order['code'] . ' ' . $order['customer']) }}">
                        <td data-label="Order">
                            <strong class="ol-code">{{ $order['code'] }}</strong>
                            <span class="ol-sub">Placed {{ $order['placed'] }}</span>
                        </td>
                        <td data-label="Customer">{{ $order['customer'] }}</td>
                        <td data-label="Service">
                            {{ $order['service'] }}
                            @foreach ($order['addons'] as $addon)
                                <span class="ol-chip">{{ $addon }}</span>
                            @endforeach
                        </td>
                        <td data-label="Weight">{{ $order['weight'] }} kg</td>
                        <td data-label="Due" class="{{ $order['overdue'] ? 'ol-late' : '' }}">
                            {{ $order['due'] }}
                            @if ($order['overdue'])
                                <span class="ol-sub ol-late">Overdue</span>
                            @endif
                        </td>
                        <td data-label="Status">
                            <span class="ol-st ol-st-{{ $order['status'] }}" data-status-label>{{ $statuses[$order['status']] }}</span>
                        </td>
                        <td class="ol-col-action">
                            @if ($order['can_advance'])
                                <button type="button" class="btn-primary ol-btn"
                                    data-advance data-next="{{ $order['next_label'] }}"
                                    @disabled(! $shift['started'])>
                                    <x-icon name="arrow-right" :size="14" /> {{ $order['next_label'] }}
                                </button>
                            @else
                                <span class="ol-sub">Waiting for cashier</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
                <tr id="no-results" @if (count($orders) > 0) hidden @endif>
                    <td colspan="7" class="ol-empty">
                        {{ count($orders) > 0 ? 'No orders match your filter.' : 'No active orders right now.' }}
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <p class="muted small ol-foot">Showing <span id="shown-count">{{ count($orders) }}</span> of {{ count($orders) }} active
        orders &middot; Completed orders are handled by the cashier.</p>
@endsection

@push('scripts')
    <script>
        @verbatim
        (function () {
            var body = document.getElementById('order-rows');
            var rows = Array.prototype.slice.call(body.querySelectorAll('tr[data-code]'));
            var search = document.getElementById('order-search');
            var chips = document.querySelectorAll('.ol-stat');
            var empty = document.getElementById('no-results');
            var shown = document.getElementById('shown-count');
            var alertBox = document.getElementById('ol-alert');
            var filter = '';

            function apply() {
                var q = search.value.trim().toLowerCase();
                var visible = 0;
                rows.forEach(function (row) {
                    var byFilter = filter === '' ||
                        (filter === 'overdue' ? row.dataset.overdue === '1' : row.dataset.status === filter);
                    var ok = byFilter && (q === '' || row.dataset.search.indexOf(q) !== -1);
                    row.hidden = !ok;
                    if (ok) visible++;
                });
                if (rows.length > 0) {
                    empty.hidden = visible !== 0;
                }
                shown.textContent = visible;
            }

            chips.forEach(function (chip) {
                chip.addEventListener('click', function () {
                    filter = chip.dataset.filter;
                    chips.forEach(function (c) { c.classList.toggle('is-active', c === chip); });
                    apply();
                });
            });
            search.addEventListener('input', apply);

            function notify(text, ok) {
                alertBox.textContent = text;
                alertBox.className = 'ol-alert ' + (ok ? 'ol-alert-ok' : 'ol-alert-err');
                alertBox.hidden = false;
            }

            // Majukan status satu langkah lewat endpoint Work session yang sudah ada.
            // "from" dikirim supaya ditolak kalau status sudah diubah orang lain.
            body.addEventListener('click', function (e) {
                var btn = e.target.closest('[data-advance]');
                if (!btn || btn.disabled) return;

                var row = btn.closest('tr');
                var code = row.dataset.code;
                var next = btn.dataset.next;

                if (!window.confirm('Update order ' + code + ' to "' + next + '"?')) return;

                btn.disabled = true;
                fetch(body.dataset.updateUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': body.dataset.csrf,
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: JSON.stringify({ order_id: code, from: row.dataset.status })
                })
                    .then(function (res) {
                        return res.json().catch(function () { return {}; }).then(function (data) {
                            return { ok: res.ok && data.ok, data: data };
                        });
                    })
                    .then(function (r) {
                        if (!r.ok) {
                            notify(r.data.message || 'Could not update the order. Reload the page and try again.', false);
                            btn.disabled = false;
                            return;
                        }
                        notify(r.data.message, true);
                        // Status baru dari server: perbarui baris tanpa muat ulang halaman
                        row.dataset.status = r.data.status;
                        var label = row.querySelector('[data-status-label]');
                        label.textContent = r.data.status_label;
                        label.className = 'ol-st ol-st-' + r.data.status;
                        var cell = btn.parentNode;
                        if (r.data.status === 'dikemas_siap_diambil') {
                            cell.innerHTML = '<span class="ol-sub">Waiting for cashier</span>';
                        } else {
                            // diproses: langkah berikutnya (dikemas) masih jatah petugas processing
                            btn.dataset.next = body.dataset.packedLabel;
                            btn.lastChild.textContent = ' ' + body.dataset.packedLabel;
                            btn.disabled = false;
                        }
                    })
                    .catch(function () {
                        notify('Network problem. Check your connection and try again.', false);
                        btn.disabled = false;
                    });
            });
        })();
        @endverbatim
    </script>
@endpush