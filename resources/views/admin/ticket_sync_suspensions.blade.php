@extends('admin.layout')

@section('title', 'Vận hành — Ngừng đồng bộ')

@section('content')
<div class="space-y-6">
    <h1 class="text-2xl font-bold text-slate-900 tracking-tight">Vận hành</h1>

    @include('admin.partials.sync_tabs', ['active' => 'suspended'])

    <div class="bg-white border border-slate-200/80 rounded-xl p-4 shadow-xs">
        <form action="{{ route('admin.suspended.store') }}" method="POST" class="grid grid-cols-1 sm:grid-cols-4 gap-3"
            onsubmit="return confirm('Ngừng đồng bộ ticket ' + this.ticket_id.value + ' lên Freshdesk?')">
            @csrf
            <div>
                <label class="block text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">Ticket ID</label>
                <input type="number" min="1" name="ticket_id" required placeholder="VD: 19990"
                    class="w-full bg-slate-50 border border-slate-200 rounded-lg px-3 py-1.5 text-xs text-slate-800 focus:outline-none focus:ring-2 focus:ring-sky-500 font-medium">
            </div>
            <div class="sm:col-span-2">
                <label class="block text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">Lý do (không bắt buộc)</label>
                <input type="text" maxlength="200" name="reason" placeholder="VD: ticket spam"
                    class="w-full bg-slate-50 border border-slate-200 rounded-lg px-3 py-1.5 text-xs text-slate-800 focus:outline-none focus:ring-2 focus:ring-sky-500 font-medium">
            </div>
            <div class="flex items-end">
                <button type="submit" class="w-full bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold px-3 py-2 rounded-lg transition-colors shadow-xs">
                    <i class="fa-solid fa-ban mr-1"></i> Ngừng đồng bộ
                </button>
            </div>
        </form>
    </div>

    <div class="bg-white border border-slate-200/80 rounded-xl p-4 shadow-xs">
        <form action="{{ route('admin.suspended.index') }}" method="GET" class="grid grid-cols-1 sm:grid-cols-4 gap-3">
            <div>
                <label class="block text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">Tìm theo Ticket ID</label>
                <input type="number" min="1" name="ticket_id" value="{{ $ticketId ?? '' }}" placeholder="VD: 19990"
                    class="w-full bg-slate-50 border border-slate-200 rounded-lg px-3 py-1.5 text-xs text-slate-800 focus:outline-none focus:ring-2 focus:ring-sky-500 font-medium">
            </div>
            <div class="flex items-end space-x-2">
                <button type="submit" class="flex-1 bg-sky-600 hover:bg-sky-700 text-white text-xs font-semibold px-3 py-2 rounded-lg transition-colors shadow-xs">
                    <i class="fa-solid fa-filter mr-1"></i> Lọc
                </button>
                <a href="{{ route('admin.suspended.index') }}" class="bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold px-3 py-2 rounded-lg border border-slate-200 transition-colors">
                    Đặt lại
                </a>
            </div>
        </form>
    </div>

    <div class="bg-white border border-slate-200/80 rounded-xl shadow-xs">
        <div class="overflow-x-auto">
        <table class="min-w-full text-xs">
            <thead class="bg-slate-50 text-left text-[11px] font-bold text-slate-500 uppercase tracking-wider">
                <tr>
                    <th class="px-4 py-3">Ticket</th>
                    <th class="px-4 py-3">Lý do</th>
                    <th class="px-4 py-3 whitespace-nowrap">Mã phản hồi</th>
                    <th class="px-4 py-3">Người thực hiện</th>
                    <th class="px-4 py-3 whitespace-nowrap">Từ lúc</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($suspensions as $suspension)
                    <tr class="hover:bg-slate-50/60">
                        <td class="px-4 py-3 font-mono font-semibold text-slate-900">{{ $suspension->ticket_id }}</td>
                        <td class="px-4 py-3 text-slate-600 max-w-md break-words">{{ $suspension->reason }}</td>
                        <td class="px-4 py-3 font-mono text-slate-600">{{ $suspension->http_status ?? '—' }}</td>
                        <td class="px-4 py-3 text-slate-600">{{ $suspension->suspended_by }}</td>
                        <td class="px-4 py-3 whitespace-nowrap text-slate-600">{{ $suspension->suspended_at?->timezone(config('app.display_timezone'))->format('H:i d/m/Y') }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            <form method="POST" action="{{ route('admin.suspended.resume', $suspension->ticket_id) }}"
                                onsubmit="return confirm('Bật lại đồng bộ ticket {{ $suspension->ticket_id }}? Hệ thống sẽ gửi một lần sync SLA.')">
                                @csrf
                                <button type="submit" class="bg-emerald-600 hover:bg-emerald-700 text-white font-semibold px-3 py-1.5 rounded-lg transition-colors">
                                    <i class="fa-solid fa-play mr-1"></i> Bật lại
                                </button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-10 text-center text-slate-500">
                            <i class="fa-solid fa-circle-check text-emerald-500 text-lg block mb-2"></i>
                            Không có ticket nào ngừng đồng bộ.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        </div>
        {{ $suspensions->links() }}
    </div>
</div>
@endsection
