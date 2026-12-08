@extends('admin.layout')

@section('title', 'Vận hành — Ticket bị chặn')

@section('content')
<div class="space-y-6">
    <h1 class="text-2xl font-bold text-slate-900 tracking-tight">Vận hành</h1>

    @include('admin.partials.sync_tabs', ['active' => 'blocked'])

    <div class="bg-white border border-slate-200/80 rounded-xl p-4 shadow-xs">
        <form action="{{ route('admin.blocked.index') }}" method="GET" class="grid grid-cols-1 sm:grid-cols-4 gap-3">
            <div>
                <label class="block text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">Ticket ID</label>
                <input type="number" min="1" name="ticket_id" value="{{ $ticketId }}" placeholder="VD: 20247"
                    class="w-full bg-slate-50 border border-slate-200 rounded-lg px-3 py-1.5 text-xs text-slate-800 focus:outline-none focus:ring-2 focus:ring-sky-500 font-medium">
            </div>
            <div class="flex items-end space-x-2">
                <button type="submit" class="flex-1 bg-sky-600 hover:bg-sky-700 text-white text-xs font-semibold px-3 py-2 rounded-lg transition-colors shadow-xs">
                    <i class="fa-solid fa-filter mr-1"></i> Lọc
                </button>
                <a href="{{ route('admin.blocked.index') }}" class="bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold px-3 py-2 rounded-lg border border-slate-200 transition-colors">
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
                    <th class="px-4 py-3 whitespace-nowrap">Sự kiện lỗi</th>
                    <th class="px-4 py-3">Sự kiện lỗi đầu tiên</th>
                    <th class="px-4 py-3">Lỗi</th>
                    <th class="px-4 py-3 whitespace-nowrap">Hàng đợi</th>
                    <th class="px-4 py-3 whitespace-nowrap">Từ lúc</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($tickets as $ticket)
                    <tr class="hover:bg-slate-50/60">
                        <td class="px-4 py-3 font-mono font-semibold text-slate-900">{{ $ticket->ticket_id }}</td>
                        <td class="px-4 py-3 text-slate-700">
                            <span class="inline-flex items-center rounded-full bg-rose-50 border border-rose-200 text-rose-700 font-semibold px-2.5 py-0.5">{{ $ticket->failed_count }}</span>
                        </td>
                        <td class="px-4 py-3 text-slate-700" title="{{ $ticket->first_event_type }}">{{ \App\Support\AdminLabels::event($ticket->first_event_type) }}</td>
                        <td class="px-4 py-3 text-slate-600 max-w-md break-words" title="{{ $ticket->last_error }}">{{ \Illuminate\Support\Str::limit((string) $ticket->last_error, 300) }}</td>
                        <td class="px-4 py-3 whitespace-nowrap">
                            @if($ticket->replay_locked)
                                <span class="inline-flex items-center rounded-full bg-violet-50 border border-violet-200 text-violet-700 font-semibold px-2.5 py-0.5">Tái xử lý (replay)</span>
                            @else
                                <span class="text-slate-600">{{ $ticket->outbox_state ? \App\Support\AdminLabels::queueState($ticket->outbox_state) : '—' }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap text-slate-600">{{ $ticket->first_event_at ? \Illuminate\Support\Carbon::parse($ticket->first_event_at, config('app.timezone'))->timezone(config('app.display_timezone'))->format('H:i d/m/Y') : '—' }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            @if($ticket->replay_locked)
                                <span class="text-[11px] text-slate-400" title="Cần đội phát triển xử lý">Đang tái xử lý</span>
                            @else
                                <form method="POST" action="{{ route('admin.blocked.unblock', $ticket->ticket_id) }}"
                                    onsubmit="return confirm('Gỡ chặn ticket {{ $ticket->ticket_id }}? {{ $ticket->failed_count }} sự kiện lỗi sẽ được xử lý lại. Hãy chắc chắn đã sửa nguyên nhân lỗi.')">
                                    @csrf
                                    <button type="submit" class="bg-amber-600 hover:bg-amber-700 text-white font-semibold px-3 py-1.5 rounded-lg transition-colors">
                                        <i class="fa-solid fa-lock-open mr-1"></i> Gỡ chặn
                                    </button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-10 text-center text-slate-500">
                            <i class="fa-solid fa-circle-check text-emerald-500 text-lg block mb-2"></i>
                            Không có ticket nào bị chặn.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        </div>
        {{ $tickets->links() }}
    </div>
</div>
@endsection
