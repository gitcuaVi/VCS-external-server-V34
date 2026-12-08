@extends('admin.layout')

@section('title', 'Vận hành — Nhóm lỗi')

@section('content')
<div class="space-y-6">
    <h1 class="text-2xl font-bold text-slate-900 tracking-tight">Vận hành</h1>

    @include('admin.partials.sync_tabs', ['active' => 'groups'])

    @php
        $kinds = [
            'permanent' => ['label' => \App\Support\AdminLabels::ERROR_KINDS['permanent'], 'class' => 'bg-rose-50 border-rose-200 text-rose-700', 'hint' => 'Freshdesk từ chối hẳn, không tự hết. Chạy lại chỉ có ích sau khi sửa nguyên nhân.'],
            'transient' => ['label' => \App\Support\AdminLabels::ERROR_KINDS['transient'], 'class' => 'bg-amber-50 border-amber-200 text-amber-700', 'hint' => 'Lỗi mạng hoặc Freshdesk quá tải, đã hết thời gian thử lại. Chạy lại thường thành công.'],
            'unknown' => ['label' => \App\Support\AdminLabels::ERROR_KINDS['unknown'], 'class' => 'bg-slate-50 border-slate-200 text-slate-600', 'hint' => 'Thông báo lỗi không có mã HTTP.'],
        ];
    @endphp

    <div class="bg-white border border-slate-200/80 rounded-xl shadow-xs">
        <div class="overflow-x-auto">
        <table class="min-w-full text-xs">
            <thead class="bg-slate-50 text-left text-[11px] font-bold text-slate-500 uppercase tracking-wider">
                <tr>
                    <th class="px-4 py-3">Lỗi</th>
                    <th class="px-4 py-3">Loại lệnh</th>
                    <th class="px-4 py-3 whitespace-nowrap">Loại lỗi</th>
                    <th class="px-4 py-3 whitespace-nowrap">Số ticket</th>
                    <th class="px-4 py-3">Ví dụ ticket</th>
                    <th class="px-4 py-3 whitespace-nowrap">Lần gần nhất</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($groups as $group)
                    @php $kind = $kinds[$group['kind']]; @endphp
                    <tr class="hover:bg-slate-50/60">
                        <td class="px-4 py-3 text-slate-600 max-w-md break-words" title="{{ $group['example'] }}">{{ \Illuminate\Support\Str::limit($group['signature'], 220) }}</td>
                        <td class="px-4 py-3 text-slate-700" title="{{ $group['operation_type'] }}">{{ \App\Support\AdminLabels::operation($group['operation_type']) }}</td>
                        <td class="px-4 py-3 whitespace-nowrap">
                            <span title="{{ $kind['hint'] }}" class="inline-flex items-center rounded-full border font-semibold px-2.5 py-0.5 {{ $kind['class'] }}">{{ $kind['label'] }}</span>
                        </td>
                        <td class="px-4 py-3 font-mono font-semibold text-slate-900">{{ $group['ticket_count'] }}</td>
                        <td class="px-4 py-3 font-mono text-slate-600">
                            @foreach($group['sample_tickets'] as $sampleId)
                                <a href="{{ route('admin.outbound.index', ['state' => 'failed', 'ticket_id' => $sampleId]) }}" class="text-sky-600 hover:underline">{{ $sampleId }}</a>@if(! $loop->last), @endif
                            @endforeach
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap text-slate-600">{{ $group['latest_at']?->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y') }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            <form method="POST" action="{{ route('admin.outbound.groups.retry', $group['id']) }}"
                                onsubmit="return confirm('Chạy lại {{ $group['ticket_count'] }} ticket của nhóm lỗi này (tối đa {{ $bulkLimit }} mỗi lần)? Chỉ nên làm sau khi đã sửa nguyên nhân.')">
                                @csrf
                                <button type="submit" class="bg-amber-600 hover:bg-amber-700 text-white font-semibold px-3 py-1.5 rounded-lg transition-colors">
                                    <i class="fa-solid fa-play mr-1"></i> Chạy lại nhóm
                                </button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-10 text-center text-slate-500">
                            <i class="fa-solid fa-circle-check text-emerald-500 text-lg block mb-2"></i>
                            Không có lệnh thất bại nào.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        </div>
        {{ $groups->links() }}
    </div>
</div>
@endsection
