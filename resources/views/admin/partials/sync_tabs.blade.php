{{-- Two views of the same job: what the server sends to Freshdesk, and tickets whose SLA calculation stopped. --}}
<div class="flex items-center space-x-1 border-b border-slate-200">
    <a href="{{ route('admin.outbound.index') }}"
        class="px-4 py-2 text-xs md:text-sm font-semibold border-b-2 -mb-px whitespace-nowrap {{ $active === 'outbound' ? 'border-sky-600 text-sky-600' : 'border-transparent text-slate-500 hover:text-slate-800' }}">
        <i class="fa-solid fa-rotate mr-1"></i> Lệnh gửi Freshdesk
    </a>
    <a href="{{ route('admin.outbound.groups') }}"
        class="px-4 py-2 text-xs md:text-sm font-semibold border-b-2 -mb-px whitespace-nowrap {{ $active === 'groups' ? 'border-sky-600 text-sky-600' : 'border-transparent text-slate-500 hover:text-slate-800' }}">
        <i class="fa-solid fa-layer-group mr-1"></i> Nhóm lỗi
    </a>
    <a href="{{ route('admin.suspended.index') }}"
        class="px-4 py-2 text-xs md:text-sm font-semibold border-b-2 -mb-px whitespace-nowrap {{ $active === 'suspended' ? 'border-sky-600 text-sky-600' : 'border-transparent text-slate-500 hover:text-slate-800' }}">
        <i class="fa-solid fa-ban mr-1"></i> Ngừng đồng bộ
        @if(($suspendedTicketCount ?? 0) > 0)
            <span class="ml-1 inline-flex items-center rounded-full bg-amber-50 border border-amber-200 text-amber-700 text-[10px] font-bold px-2 py-0.5">{{ $suspendedTicketCount }}</span>
        @endif
    </a>
    <a href="{{ route('admin.blocked.index') }}"
        class="px-4 py-2 text-xs md:text-sm font-semibold border-b-2 -mb-px whitespace-nowrap {{ $active === 'blocked' ? 'border-sky-600 text-sky-600' : 'border-transparent text-slate-500 hover:text-slate-800' }}">
        <i class="fa-solid fa-lock mr-1"></i> Ticket bị chặn
        @if(($blockedTicketCount ?? 0) > 0)
            <span class="ml-1 inline-flex items-center rounded-full bg-rose-50 border border-rose-200 text-rose-700 text-[10px] font-bold px-2 py-0.5">{{ $blockedTicketCount }}</span>
        @endif
    </a>
</div>
