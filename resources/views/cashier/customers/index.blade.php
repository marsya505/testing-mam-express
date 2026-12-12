@extends('Layouts.cashier')

@section('title', 'Customers - Mam Express')
@section('breadcrumb', 'Customer')

@section('content')
    @php $panelOpen = $errors->any(); @endphp

    <style>
        .cx-toolbar {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 16px;
        }

        .cx-search {
            position: relative;
            flex: 1 1 280px;
            min-width: 240px;
        }

        .cx-search .search-icon {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #6b7f78;
            pointer-events: none;
        }

        .cx-search input {
            width: 100%;
            height: 46px;
            padding: 0 16px 0 42px;
            border: 1px solid #dfe8e4;
            border-radius: 12px;
            background: #fff;
            font-size: 14px;
            outline: none;
        }

        .cx-search input:focus {
            border-color: #0f7a63;
            box-shadow: 0 0 0 3px rgba(15, 122, 99, .12);
        }

        .cx-select {
            height: 46px;
            padding: 0 38px 0 16px;
            border: 1px solid #dfe8e4;
            border-radius: 12px;
            background: #fff;
            font-size: 14px;
            font-weight: 600;
            color: #12332d;
            cursor: pointer;
            outline: none;
        }

        .cx-select:focus {
            border-color: #0f7a63;
            box-shadow: 0 0 0 3px rgba(15, 122, 99, .12);
        }

        .cx-count {
            font-size: 13px;
            color: #6b7f78;
            white-space: nowrap;
        }

        .cx-card {
            background: #fff;
            border: 1px solid #e3ebe7;
            border-radius: 16px;
            overflow: hidden;
        }

        .cx-scroll {
            overflow-x: auto;
        }

        .cx-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 760px;
        }

        .cx-table thead th {
            background: #eef4f1;
            color: #6b7f78;
            font-size: 13px;
            font-weight: 500;
            text-align: left;
            padding: 16px 20px;
        }

        .cx-table tbody td {
            padding: 16px 20px;
            border-top: 1px solid #edf2ef;
            vertical-align: middle;
            font-size: 14px;
            color: #12332d;
        }

        .cx-table tbody tr[data-search]:hover {
            background: #f7faf8;
        }

        .cx-cust {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .cx-avatar {
            width: 38px;
            height: 38px;
            flex-shrink: 0;
            border-radius: 50%;
            background: #dff1ea;
            color: #0f7a63;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 14px;
        }

        .cx-name {
            display: block;
            font-weight: 700;
            font-size: 15px;
        }

        .cx-sub {
            display: block;
            margin-top: 2px;
            font-size: 12px;
            color: #6b7f78;
        }

        .cx-pill {
            display: inline-block;
            padding: 3px 10px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 500;
        }

        .cx-pill-blue {
            background: #e3edfb;
            color: #2c5aa0;
        }

        .cx-pill-green {
            background: #dcf2e5;
            color: #1f6b45;
        }

        .cx-pill-gold {
            background: #fdf0d5;
            color: #9a6a12;
        }

        .cx-actions {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }

        .cx-link {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-weight: 600;
            font-size: 13px;
            color: #0f7a63;
            text-decoration: none;
        }

        .cx-link:hover {
            text-decoration: underline;
        }

        .cx-btn {
            padding: 8px 14px;
            border: 1px solid #dfe8e4;
            border-radius: 10px;
            background: #fff;
            font-size: 13px;
            font-weight: 600;
            color: #12332d;
            cursor: pointer;
        }

        .cx-btn:hover {
            background: #f4f8f6;
        }

        .cx-btn-danger {
            color: #c0392b;
            border-color: #f1d3cf;
        }

        .cx-btn-danger:hover {
            background: #fdf3f2;
        }

        .cx-empty {
            text-align: center;
            padding: 36px 20px !important;
            color: #6b7f78 !important;
        }

        .cx-foot {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 14px;
            font-size: 13px;
            color: #6b7f78;
        }
    </style>

    <div class="page-head">
        <div>
            <h1>Customer</h1>
            <p class="muted">One WhatsApp number for an easy-to-find laundry history.</p>
        </div>
        <button type="button" class="btn btn-auto" id="open-panel"><x-icon name="plus" :size="16" /> New
            Customer</button>
    </div>

    @if (session('success'))
        <div class="alert">{{ session('success') }}</div>
    @endif

    <div class="cust-layout {{ $panelOpen ? 'is-open' : '' }}" id="cust-layout">

        {{-- DAFTAR PELANGGAN --}}
        <div class="cust-list">
            <div class="cx-toolbar">
                <div class="cx-search">
                    <x-icon name="search" :size="16" class="search-icon" />
                    <input type="search" id="customer-search" placeholder="Search by name or WhatsApp number"
                        autocomplete="off">
                </div>
                <select id="customer-filter" class="cx-select" aria-label="Filter customers">
                    <option value="all">All customers</option>
                    <option value="has">Has orders</option>
                    <option value="none">No orders yet</option>
                </select>
                <select id="customer-sort" class="cx-select" aria-label="Sort customers">
                    <option value="recent">Most recent visit</option>
                    <option value="name">Name A–Z</option>
                    <option value="orders">Most orders</option>
                </select>
                <span class="cx-count"><span id="top-count">{{ count($customers) }}</span> customers</span>
            </div>

            <div class="cx-card">
                <div class="cx-scroll">
                    <table class="cx-table">
                        <thead>
                            <tr>
                                <th>Customer</th>
                                <th>Orders</th>
                                <th>Last visit</th>
                                <th>Type</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody id="customer-rows">
                            @foreach ($customers as $customer)
                                @php
                                    $n = $customer['orders'] ?? 0;
                                    [$typeLabel, $typeClass] =
                                        $n >= 5
                                            ? ['Loyal', 'cx-pill-gold']
                                            : ($n >= 2
                                                ? ['Regular', 'cx-pill-green']
                                                : ['New', 'cx-pill-blue']);
                                @endphp
                                <tr data-search="{{ strtolower($customer['name']) }} {{ $customer['phone'] }} {{ preg_replace('/\D/', '', $customer['phone']) }}"
                                    data-digits="{{ preg_replace('/\D/', '', $customer['phone']) }}"
                                    data-name="{{ strtolower($customer['name']) }}" data-orders="{{ $n }}"
                                    data-visit="{{ $customer['last_visit']->timestamp }}">
                                    <td>
                                        <div class="cx-cust">
                                            <span
                                                class="cx-avatar">{{ mb_strtoupper(mb_substr($customer['name'], 0, 1)) }}</span>
                                            <div>
                                                <strong class="cx-name">{{ $customer['name'] }}</strong>
                                                <span class="cx-sub">{{ $customer['phone'] }}</span>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <strong>{{ $n }}</strong>
                                        <span class="cx-sub">{{ $customer['orders'] === 1 ? 'order' : 'orders' }}</span>
                                    </td>
                                    <td>
                                        {{ $customer['last_visit']->format('j M Y') }}
                                        <span class="cx-sub">{{ $customer['last_visit']->diffForHumans() }}</span>
                                    </td>
                                    <td><span class="cx-pill {{ $typeClass }}">{{ $typeLabel }}</span></td>
                                    <td>
                                        <div class="cx-actions">
                                            <a href="{{ route('cashier.customers.history', ['customer' => $customer['id']]) }}"
                                                class="cx-link">History <x-icon name="arrow-right" :size="13" /></a>

                                            <button type="button" class="cx-btn" data-edit-customer
                                                data-id="{{ $customer['id'] }}" data-nama="{{ $customer['name'] }}"
                                                data-phone="{{ $customer['phone'] }}">
                                                Edit
                                            </button>

                                            <button type="button" class="cx-btn cx-btn-danger" data-delete-customer
                                                data-id="{{ $customer['id'] }}" data-nama="{{ $customer['name'] }}"
                                                data-orders="{{ $n }}">
                                                Delete
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                            <tr id="no-results" hidden>
                                <td colspan="5" class="cx-empty">No customers found.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="cx-foot">
                <span>Showing <span id="shown-count">{{ count($customers) }}</span> of
                    {{ count($customers) }} customers &bull; Sorted by <span id="sort-label">most recent
                        visit</span></span>
            </div>
        </div>

        {{-- FORM PELANGGAN BARU --}}
        <aside class="side-panel card" id="customer-panel" {{ $panelOpen ? '' : 'hidden' }}>
            <div class="panel-head">
                <div>
                    <h2 class="panel-title">+ New Customer</h2>
                    <p class="muted small">Fill out the form before accepting the laundry.</p>
                </div>
                <button type="button" class="icon-btn" id="close-panel" aria-label="Close"><x-icon name="x"
                        :size="16" /></button>
            </div>

            <form id="customer-form" action="{{ route('cashier.customers.store') }}" method="POST"
                data-existing="{{ json_encode($existing) }}" novalidate>
                @csrf

                <label for="full_name">Full name *</label>
                <input type="text" id="full_name" name="full_name" placeholder="Full name"
                    value="{{ old('full_name') }}">
                @error('full_name')
                    <p class="error">{{ $message }}</p>
                @enderror

                <label for="cust_whatsapp">WhatsApp number *</label>
                <div class="field">
                    <input type="tel" id="cust_whatsapp" name="whatsapp" inputmode="numeric"
                        placeholder="0812 3456 7890" value="{{ old('whatsapp') }}" autocomplete="off">
                    <x-icon name="check-circle" class="field-icon ok" id="cust-check" hidden />
                </div>
                <p id="cust-hint" class="hint"></p>
                @error('whatsapp')
                    <p class="error">{{ $message }}</p>
                @enderror

                <label for="notes">Customer notes (optional)</label>
                <input type="text" id="notes" name="notes" placeholder="Add a note"
                    value="{{ old('notes') }}">

                <div class="valid-box info-gap">
                    <x-icon name="check-circle" :size="18" />
                    <div>
                        <strong>Invoices via WhatsApp</strong><br>
                        <span class="small">Make sure the number is active and has been confirmed by the customer.</span>
                    </div>
                </div>

                <div class="panel-actions">
                    <button type="submit" class="btn"><x-icon name="check" :size="16" /> Save
                        Customer</button>
                    <button type="button" class="btn-outline btn-block" id="cancel-panel">Cancel</button>
                </div>

                <p class="muted small">* Required field. New customers will appear automatically on the order form.</p>
            </form>
        </aside>
    </div>
@endsection

@push('scripts')
    <script>
        (function() {
            var layout = document.getElementById('cust-layout');
            var panel = document.getElementById('customer-panel');
            var form = document.getElementById('customer-form');
            var openBtn = document.getElementById('open-panel');
            var closeBtn = document.getElementById('close-panel');
            var cancelBtn = document.getElementById('cancel-panel');

            var nameInput = document.getElementById('full_name');
            var wa = document.getElementById('cust_whatsapp');
            var notes = document.getElementById('notes');
            var check = document.getElementById('cust-check');
            var hint = document.getElementById('cust-hint');

            var existing = JSON.parse(form.dataset.existing || '[]');

            function normalize(v) {
                var d = v.replace(/\D/g, '');
                return d.indexOf('62') === 0 ? '0' + d.slice(2) : d;
            }

            // ---- Panel buka / tutup ----
            function openPanel() {
                panel.hidden = false;
                layout.classList.add('is-open');
                nameInput.focus();
            }

            function closePanel() {
                panel.hidden = true;
                layout.classList.remove('is-open');
                nameInput.value = '';
                wa.value = '';
                notes.value = '';
                form.querySelectorAll('.error').forEach(function(el) {
                    el.remove();
                });
                validate();
            }

            openBtn.addEventListener('click', openPanel);
            closeBtn.addEventListener('click', closePanel);
            cancelBtn.addEventListener('click', closePanel);

            // ---- Cek nomor WhatsApp ----
            function validate() {
                var d = normalize(wa.value);
                wa.classList.remove('is-valid', 'is-invalid');
                check.hidden = true;
                hint.textContent = '';
                hint.className = 'hint';

                if (d.length < 10) return;

                if (!/^08\d{8,11}$/.test(d)) {
                    hint.textContent = 'Enter a valid Indonesian WhatsApp number.';
                    return;
                }
                if (existing.indexOf(d) !== -1) {
                    wa.classList.add('is-invalid');
                    hint.textContent = 'This number is already registered.';
                    hint.className = 'hint err';
                    return;
                }
                wa.classList.add('is-valid');
                check.hidden = false;
                hint.textContent = 'The number is not registered. Ready to save.';
                hint.className = 'hint ok';
            }

            wa.addEventListener('input', validate);
            validate();

            // ---- Pencarian, filter, dan urutan pelanggan ----
            var search = document.getElementById('customer-search');
            var filter = document.getElementById('customer-filter');
            var sort = document.getElementById('customer-sort');
            var tbody = document.getElementById('customer-rows');
            var rows = Array.prototype.slice.call(document.querySelectorAll('#customer-rows tr[data-search]'));
            var empty = document.getElementById('no-results');
            var shown = document.getElementById('shown-count');
            var topCount = document.getElementById('top-count');
            var sortLabel = document.getElementById('sort-label');

            var sortNames = {
                recent: 'most recent visit',
                name: 'name A–Z',
                orders: 'most orders'
            };

            function applyList() {
                var q = search.value.trim().toLowerCase();
                var qDigits = q.replace(/\D/g, '');
                var f = filter.value;
                var s = sort.value;
                var visible = 0;

                rows.sort(function(a, b) {
                    if (s === 'name') return a.dataset.name.localeCompare(b.dataset.name);
                    if (s === 'orders') return Number(b.dataset.orders) - Number(a.dataset.orders);
                    return Number(b.dataset.visit) - Number(a.dataset.visit);
                });

                rows.forEach(function(row) {
                    var matchText = q === '' ||
                        row.dataset.search.indexOf(q) !== -1 ||
                        (qDigits !== '' && row.dataset.digits.indexOf(qDigits) !== -1);
                    var orderCount = Number(row.dataset.orders);
                    var matchFilter = f === 'all' ||
                        (f === 'has' && orderCount > 0) ||
                        (f === 'none' && orderCount === 0);
                    var ok = matchText && matchFilter;

                    row.hidden = !ok;
                    if (ok) visible++;
                    tbody.insertBefore(row, empty);
                });

                empty.hidden = visible !== 0;
                shown.textContent = visible;
                topCount.textContent = visible;
                sortLabel.textContent = sortNames[s];
            }

            search.addEventListener('input', applyList);
            filter.addEventListener('change', applyList);
            sort.addEventListener('change', applyList);
        })();
    </script>

    {{-- Flash messages (remove this block if your layout already shows status/error) --}}
    @if (session('status'))
        <div
            class="fixed bottom-6 right-6 z-50 text-sm text-teal-800 bg-teal-50 border border-teal-200 rounded-lg px-4 py-3 shadow">
            {{ session('status') }}</div>
    @endif
    @if (session('error'))
        <div
            class="fixed bottom-6 right-6 z-50 max-w-sm text-sm text-red-700 bg-red-50 border border-red-200 rounded-lg px-4 py-3 shadow">
            {{ session('error') }}</div>
    @endif

    {{-- Edit customer --}}
    <dialog id="edit-customer-dialog" class="w-[92%] max-w-md rounded-2xl p-0 shadow-xl backdrop:bg-black/40">
        <form method="POST" action="" class="p-6 space-y-5">
            @csrf
            @method('PATCH')
            <input type="hidden" name="edit_id" value="{{ old('edit_id') }}">

            <div>
                <h2 class="text-lg font-semibold text-[#12332d]">Edit customer</h2>
                <p class="mt-1 text-sm text-gray-500">Update the name or WhatsApp number. Order history stays linked to
                    this customer.</p>
            </div>

            <div>
                <label for="edit-nama" class="block text-sm mb-1.5">Customer name</label>
                <input type="text" id="edit-nama" name="nama" maxlength="100" value="{{ old('nama') }}"
                    class="w-full border border-gray-200 rounded-lg px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-teal-600 @error('nama', 'customerEdit') border-red-500 @enderror">
                @error('nama', 'customerEdit')
                    <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="edit-phone" class="block text-sm mb-1.5">WhatsApp number</label>
                <input type="text" id="edit-phone" name="no_telepon" inputmode="tel"
                    value="{{ old('no_telepon') }}"
                    class="w-full border border-gray-200 rounded-lg px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-teal-600 @error('no_telepon', 'customerEdit') border-red-500 @enderror">
                @error('no_telepon', 'customerEdit')
                    <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                @enderror
            </div>

            <div class="flex justify-end gap-3 pt-1">
                <button type="button" onclick="this.closest('dialog').close()"
                    class="rounded-lg border border-gray-200 bg-white px-5 py-2.5 text-sm font-semibold hover:bg-gray-50">Cancel</button>
                <button type="submit"
                    class="rounded-lg bg-teal-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-teal-800">Save
                    changes</button>
            </div>
        </form>
    </dialog>

    {{-- Delete customer --}}
    <dialog id="delete-customer-dialog" class="w-[92%] max-w-sm rounded-2xl p-0 shadow-xl backdrop:bg-black/40">
        <form method="POST" action="" class="p-6">
            @csrf
            @method('DELETE')

            <div class="flex items-start gap-4">
                <span
                    class="w-11 h-11 shrink-0 rounded-full bg-red-50 text-red-600 flex items-center justify-center text-xl">
                    <i class="ti ti-trash"></i>
                </span>
                <div>
                    <h2 class="text-lg font-semibold text-[#12332d]">Delete customer?</h2>
                    <p data-allowed class="mt-1 text-sm text-gray-500">
                        <span class="font-semibold" data-name></span> will be permanently removed. This cannot be undone.
                    </p>
                    <p data-blocked class="hidden mt-1 text-sm text-gray-500">
                        <span class="font-semibold" data-name></span> has <span data-blocked-count></span> order(s), so the
                        customer cannot be deleted. Order history must stay intact. You can still edit the customer's
                        details.
                    </p>
                </div>
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <button type="button" onclick="this.closest('dialog').close()"
                    class="rounded-lg border border-gray-200 bg-white px-5 py-2.5 text-sm font-semibold hover:bg-gray-50">Cancel</button>
                <button type="submit" data-confirm
                    class="rounded-lg bg-red-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-red-700">Yes,
                    delete</button>
            </div>
        </form>
    </dialog>

    <script>
        (function() {
            const base = @json(url('cashier/customers'));
            const editDialog = document.getElementById('edit-customer-dialog');
            const deleteDialog = document.getElementById('delete-customer-dialog');

            function openEdit(id, nama, phone) {
                editDialog.querySelector('form').action = base + '/' + id;
                editDialog.querySelector('[name=edit_id]').value = id;
                editDialog.querySelector('[name=nama]').value = nama ?? '';
                editDialog.querySelector('[name=no_telepon]').value = phone ?? '';
                editDialog.showModal();
            }

            document.querySelectorAll('[data-edit-customer]').forEach(btn => {
                btn.addEventListener('click', () => openEdit(btn.dataset.id, btn.dataset.nama, btn.dataset
                    .phone));
            });

            document.querySelectorAll('[data-delete-customer]').forEach(btn => {
                btn.addEventListener('click', () => {
                    const orders = parseInt(btn.dataset.orders || '0', 10);

                    deleteDialog.querySelector('form').action = base + '/' + btn.dataset.id;
                    deleteDialog.querySelectorAll('[data-name]').forEach(el => el.textContent = btn
                        .dataset.nama);
                    deleteDialog.querySelector('[data-blocked-count]').textContent = orders;
                    deleteDialog.querySelector('[data-allowed]').classList.toggle('hidden', orders > 0);
                    deleteDialog.querySelector('[data-blocked]').classList.toggle('hidden', orders ===
                        0);
                    deleteDialog.querySelector('[data-confirm]').classList.toggle('hidden', orders > 0);
                    deleteDialog.showModal();
                });
            });

            // Click outside the box closes the dialog (Esc works by default)
            [editDialog, deleteDialog].forEach(d => d.addEventListener('click', e => {
                if (e.target === d) d.close();
            }));

            @if ($errors->customerEdit->any())
                // Reopen the edit dialog so the validation errors are visible
                openEdit(@json(old('edit_id')), @json(old('nama')), @json(old('no_telepon')));
            @endif
        })();
    </script>
@endpush
