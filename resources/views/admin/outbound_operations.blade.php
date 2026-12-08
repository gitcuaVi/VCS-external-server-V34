@extends('admin.layout')

@section('title', 'Vận hành — Lệnh gửi Freshdesk')

@section('content')
@php
    $fmt = fn ($value) => $value?->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y');
    $kindLabels = \App\Support\AdminLabels::ERROR_KIND_FILTER;
    // Which bulk buttons make sense for the rows shown.
    $selectable = in_array($state, ['failed', 'retrying', 'ready', 'acknowledged'], true);
@endphp
<div class="space-y-6">
    <div class="flex items-start justify-between gap-4">
        <div>
        <h1 class="text-2xl font-bold text-slate-900 tracking-tight">Vận hành</h1>
        <p class="text-xs text-slate-500 mt-1">
            Các lệnh server gửi lên Freshdesk. Lệnh <strong>thất bại</strong> đã ngừng gửi lại:
            "Đồng bộ lại ticket" tạo một lần đồng bộ SLA mới; "Chạy lại" tạo bản sao của lệnh đổi hạn xử lý hoặc đổi nhóm xử lý.
        </p>
        </div>
        <a href="{{ route('admin.dashboard') }}" class="flex-shrink-0 text-xs font-semibold text-sky-600 hover:text-sky-800 whitespace-nowrap">
            Xem tổng quan ở Dashboard &rarr;
        </a>
    </div>

    @include('admin.partials.sync_tabs', ['active' => 'outbound'])

    <div class="bg-white border border-slate-200/80 rounded-xl p-4 shadow-xs">
        <form action="{{ route('admin.outbound.index') }}" method="GET" class="grid grid-cols-1 sm:grid-cols-5 gap-3">
            <div>
                <label class="block text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">Trạng thái</label>
                <select name="state" class="w-full bg-slate-50 border border-slate-200 rounded-lg px-3 py-1.5 text-xs text-slate-800 focus:outline-none focus:ring-2 focus:ring-sky-500 font-medium">
                    @foreach($states as $option)
                        <option value="{{ $option }}" @selected($state === $option)>{{ \App\Support\AdminLabels::operationState($option) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">Loại lệnh</label>
                <select name="type" class="w-full bg-slate-50 border border-slate-200 rounded-lg px-3 py-1.5 text-xs text-slate-800 focus:outline-none focus:ring-2 focus:ring-sky-500 font-medium">
                    <option value="">Tất cả</option>
                    @foreach($types as $option)
                        <option value="{{ $option }}" @selected($type === $option)>{{ \App\Support\AdminLabels::operation($option) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">Loại lỗi</label>
                <select name="kind" class="w-full bg-slate-50 border border-slate-200 rounded-lg px-3 py-1.5 text-xs text-slate-800 focus:outline-none focus:ring-2 focus:ring-sky-500 font-medium">
                    <option value="">Tất cả</option>
                    @foreach($kindLabels as $value => $label)
                        <option value="{{ $value }}" @selected($kind === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">Ticket ID</label>
                <input type="number" min="1" name="ticket_id" value="{{ $ticketId }}" placeholder="VD: 90388"
                    class="w-full bg-slate-50 border border-slate-200 rounded-lg px-3 py-1.5 text-xs text-slate-800 focus:outline-none focus:ring-2 focus:ring-sky-500 font-medium">
            </div>
            <div class="flex items-end space-x-2">
                <button type="submit" class="flex-1 bg-sky-600 hover:bg-sky-700 text-white text-xs font-semibold px-3 py-2 rounded-lg transition-colors shadow-xs">
                    <i class="fa-solid fa-filter mr-1"></i> Lọc
                </button>
                <a href="{{ route('admin.outbound.index') }}" class="bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold px-3 py-2 rounded-lg border border-slate-200 transition-colors">
                    Đặt lại
                </a>
            </div>
        </form>
    </div>

    @if($selectable)
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div id="bulk-bar" class="hidden items-center gap-2 bg-white border border-sky-200 rounded-xl px-4 py-2 shadow-xs">
                <span class="text-xs font-semibold text-slate-700">Đã chọn <strong id="bulk-count">0</strong> / tối đa {{ $bulkLimit }}</span>
                @if($state === 'failed')
                    <button type="button" data-bulk="retry" data-confirm="Chạy lại các dòng đã chọn? Lỗi cố định như 400 sẽ lại thất bại nếu chưa sửa nguyên nhân."
                        class="bg-amber-600 hover:bg-amber-700 text-white text-xs font-semibold px-3 py-1.5 rounded-lg transition-colors">
                        <i class="fa-solid fa-play mr-1"></i> Chạy lại
                    </button>
                    <button type="button" data-bulk="ack" data-prompt="Ghi chú cho các dòng này (không bắt buộc):"
                        class="bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold px-3 py-1.5 rounded-lg transition-colors">
                        <i class="fa-solid fa-check mr-1"></i> Đã xử lý
                    </button>
                @elseif($state === 'acknowledged')
                    <button type="button" data-bulk="unack" data-confirm="Đưa các dòng đã chọn trở lại danh sách thất bại?"
                        class="bg-slate-600 hover:bg-slate-700 text-white text-xs font-semibold px-3 py-1.5 rounded-lg transition-colors">
                        <i class="fa-solid fa-rotate-left mr-1"></i> Bỏ đánh dấu
                    </button>
                @else
                    <button type="button" data-bulk="stop" data-confirm="Dừng các lệnh đã chọn? Chúng chuyển sang trạng thái thất bại và có thể chạy lại."
                        class="bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold px-3 py-1.5 rounded-lg transition-colors">
                        <i class="fa-solid fa-stop mr-1"></i> Dừng
                    </button>
                @endif
            </div>

            @if($state === 'failed')
                <form method="POST" action="{{ route('admin.outbound.hide_old') }}" class="ml-auto"
                    onsubmit="return confirm('Ẩn mọi lệnh đổi Due Date / Group đã có lệnh cùng loại mới hơn? Dữ liệu vẫn được giữ, xem lại ở trạng thái đã xử lý.')">
                    @csrf
                    <button type="submit" class="bg-white hover:bg-slate-50 text-slate-700 text-xs font-semibold px-3 py-2 rounded-lg border border-slate-200 transition-colors shadow-xs">
                        <i class="fa-solid fa-eye-slash mr-1"></i> Ẩn lệnh cũ đã có lệnh mới hơn
                    </button>
                </form>
            @endif
        </div>
    @endif

    <div class="bg-white border border-slate-200/80 rounded-xl shadow-xs">
        <div class="overflow-x-auto">
        <table class="min-w-full text-xs">
            <thead class="bg-slate-50 text-left text-[11px] font-bold text-slate-500 uppercase tracking-wider">
                <tr>
                    @if($selectable)
                        <th class="px-4 py-3 w-8"><input type="checkbox" id="select-all" class="h-4 w-4 rounded border-slate-300 text-sky-600 focus:ring-sky-500" title="Chọn tất cả dòng đang hiện"></th>
                    @endif
                    <th class="px-4 py-3">Ticket</th>
                    <th class="px-4 py-3">Loại</th>
                    <th class="px-4 py-3">Lỗi gần nhất</th>
                    <th class="px-4 py-3 whitespace-nowrap">Lần thử</th>
                    <th class="px-4 py-3 whitespace-nowrap">Tạo lúc</th>
                    <th class="px-4 py-3 whitespace-nowrap">Cập nhật</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($operations as $op)
                    <tr class="hover:bg-slate-50/60 cursor-pointer" data-row>
                        @if($selectable)
                            <td class="px-4 py-3"><input type="checkbox" value="{{ $op->operation_id }}" data-select class="h-4 w-4 rounded border-slate-300 text-sky-600 focus:ring-sky-500"></td>
                        @endif
                        <td class="px-4 py-3 font-mono font-semibold text-slate-900">{{ $op->ticket_id }}</td>
                        <td class="px-4 py-3 text-slate-700" title="{{ $op->operation_type }}">{{ \App\Support\AdminLabels::operation($op->operation_type) }}</td>
                        <td class="px-4 py-3 text-slate-600 max-w-md break-words">{{ \Illuminate\Support\Str::limit((string) $op->last_error, 300) }}</td>
                        <td class="px-4 py-3 whitespace-nowrap text-slate-600">
                            {{ $op->attempt_count }}
                            @if($op->state === 'ready' && $op->last_error && $op->available_at)
                                <span class="block text-[11px] text-amber-600">thử tiếp {{ $op->available_at->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m') }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap text-slate-600">{{ $fmt($op->created_at) }}</td>
                        <td class="px-4 py-3 whitespace-nowrap text-slate-600">{{ $fmt($op->updated_at) }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            <div class="flex items-center justify-end gap-2">
                            @if($op->acknowledged_at)
                                <form method="POST" action="{{ route('admin.outbound.unack', $op->operation_id) }}"
                                    onsubmit="return confirm('Đưa dòng này trở lại danh sách thất bại?')">
                                    @csrf
                                    <button type="submit" class="bg-slate-600 hover:bg-slate-700 text-white font-semibold px-3 py-1.5 rounded-lg transition-colors">
                                        <i class="fa-solid fa-rotate-left mr-1"></i> Bỏ đánh dấu
                                    </button>
                                </form>
                            @elseif(isset($suspendedTickets[$op->ticket_id]) && in_array($op->state, ['failed', 'ready'], true))
                                <form method="POST" action="{{ route('admin.suspended.resume', $op->ticket_id) }}"
                                    onsubmit="return confirm('Bật lại đồng bộ ticket {{ $op->ticket_id }}? Hệ thống sẽ gửi một lần sync SLA.')">
                                    @csrf
                                    <button type="submit" class="bg-emerald-600 hover:bg-emerald-700 text-white font-semibold px-3 py-1.5 rounded-lg transition-colors"
                                        title="Ticket đang ngừng đồng bộ nên mọi lệnh gửi lên Freshdesk bị bỏ qua">
                                        <i class="fa-solid fa-play mr-1"></i> Bật lại đồng bộ
                                    </button>
                                </form>
                            @elseif($op->state === 'failed' && $op->operation_type === 'sync_sla')
                                <form method="POST" action="{{ route('admin.outbound.resync', $op->ticket_id) }}"
                                    onsubmit="return confirm('Đồng bộ lại ticket {{ $op->ticket_id }} lên Freshdesk?')">
                                    @csrf
                                    <button type="submit" class="bg-sky-600 hover:bg-sky-700 text-white font-semibold px-3 py-1.5 rounded-lg transition-colors">
                                        <i class="fa-solid fa-rotate mr-1"></i> Đồng bộ lại ticket
                                    </button>
                                </form>
                            @elseif($op->state === 'completed' && $op->operation_type === 'create_followup_ticket' && ! empty($op->payload['link_note_error']))
                                <form method="POST" action="{{ route('admin.outbound.followup_note', $op->operation_id) }}"
                                    onsubmit="return confirm('Thêm lại ghi chú liên kết vào ticket {{ $op->remote_id }}?')">
                                    @csrf
                                    <button type="submit" class="bg-amber-600 hover:bg-amber-700 text-white font-semibold px-3 py-1.5 rounded-lg transition-colors">
                                        <i class="fa-solid fa-note-sticky mr-1"></i> Thêm lại ghi chú
                                    </button>
                                </form>
                            @elseif(isset($retryableIds[$op->operation_id]))
                                <form method="POST" action="{{ route('admin.outbound.retry', $op->operation_id) }}"
                                    onsubmit="return confirm('Chạy lại {{ $op->operation_type }} cho ticket {{ $op->ticket_id }}?')">
                                    @csrf
                                    <button type="submit" class="bg-amber-600 hover:bg-amber-700 text-white font-semibold px-3 py-1.5 rounded-lg transition-colors">
                                        <i class="fa-solid fa-play mr-1"></i> Chạy lại
                                    </button>
                                </form>
                            @elseif($op->state === 'failed' && in_array($op->operation_type, $retryableCommands, true))
                                <span class="text-[11px] text-slate-400" title="Ticket đã có lệnh cùng loại mới hơn">Đã có lệnh mới hơn</span>
                            @endif
                            @if($op->state === 'failed' && ! $op->acknowledged_at)
                                <form method="POST" action="{{ route('admin.outbound.ack', $op->operation_id) }}"
                                    onsubmit="const note = window.prompt('Ghi chú cho dòng này (không bắt buộc):', ''); if (note === null) return false; this.note.value = note.trim(); return true;">
                                    @csrf
                                    <input type="hidden" name="note" value="">
                                    <button type="submit" class="bg-white hover:bg-emerald-50 text-emerald-700 font-semibold px-3 py-1.5 rounded-lg border border-emerald-200 transition-colors">
                                        <i class="fa-solid fa-check mr-1"></i> Đã xử lý
                                    </button>
                                </form>
                            @endif
                            </div>
                        </td>
                    </tr>
                    <tr class="hidden bg-slate-50/70" data-detail>
                        <td colspan="{{ $selectable ? 8 : 7 }}" class="px-6 py-4">
                            <div class="space-y-3">
                                @if($op->acknowledged_at)
                                    <div class="text-[11px] text-emerald-700 font-semibold">
                                        Đã xử lý bởi {{ $op->acknowledged_by }} lúc {{ $fmt($op->acknowledged_at) }}@if($op->acknowledged_note) — {{ $op->acknowledged_note }}@endif
                                    </div>
                                @endif
                                <div>
                                    <div class="text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">Lỗi đầy đủ</div>
                                    <pre class="whitespace-pre-wrap break-words font-mono text-[11px] text-slate-700 bg-white border border-slate-200 rounded-lg p-3">{{ $op->last_error ?: '—' }}</pre>
                                </div>
                                @if($op->payload)
                                    <div>
                                        <div class="text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">Dữ liệu gửi đi (payload)</div>
                                        <pre class="whitespace-pre-wrap break-words font-mono text-[11px] text-slate-700 bg-white border border-slate-200 rounded-lg p-3">{{ \Illuminate\Support\Str::limit((string) json_encode($op->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), 3000) }}</pre>
                                    </div>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $selectable ? 8 : 7 }}" class="px-4 py-8 text-center text-slate-500">Không có thao tác nào.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        </div>
        {{ $operations->links() }}
    </div>

    @if($selectable)
        <form id="bulk-form" method="POST" action="{{ route('admin.outbound.bulk') }}" class="hidden">
            @csrf
        </form>
    @endif
</div>

<script>
    (function () {
        const limit = {{ $bulkLimit }};
        const boxes = () => Array.from(document.querySelectorAll('[data-select]'));
        const bar = document.getElementById('bulk-bar');

        function refreshBar() {
            const picked = boxes().filter(box => box.checked).length;
            if (!bar) return;
            document.getElementById('bulk-count').textContent = picked;
            bar.classList.toggle('hidden', picked === 0);
            bar.classList.toggle('flex', picked > 0);
        }

        const all = document.getElementById('select-all');
        if (all) {
            all.addEventListener('change', () => {
                boxes().slice(0, limit).forEach(box => { box.checked = all.checked; });
                refreshBar();
            });
        }
        boxes().forEach(box => box.addEventListener('change', refreshBar));

        // Click a row (outside its buttons and checkbox) to show the full error.
        document.querySelectorAll('[data-row]').forEach(row => {
            row.addEventListener('click', event => {
                if (event.target.closest('button, a, input, form')) return;
                row.nextElementSibling.classList.toggle('hidden');
            });
        });

        document.querySelectorAll('[data-bulk]').forEach(button => {
            button.addEventListener('click', () => {
                const ids = boxes().filter(box => box.checked).map(box => box.value);
                if (ids.length === 0) return;
                if (ids.length > limit) {
                    window.alert('Mỗi lần chọn tối đa ' + limit + ' dòng.');
                    return;
                }
                if (button.dataset.confirm && !window.confirm(button.dataset.confirm)) return;

                let note = '';
                if (button.dataset.prompt) {
                    note = window.prompt(button.dataset.prompt, '');
                    if (note === null) return;
                }

                const form = document.getElementById('bulk-form');
                form.querySelectorAll('input:not([name="_token"])').forEach(input => input.remove());
                const add = (name, value) => {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = name;
                    input.value = value;
                    form.appendChild(input);
                };
                add('action', button.dataset.bulk);
                add('note', note.trim());
                ids.forEach(id => add('ids[]', id));
                form.submit();
            });
        });
    })();
</script>
@endsection
