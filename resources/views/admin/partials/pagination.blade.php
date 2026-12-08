{{-- Default pagination bar for every admin list. Always shown, even for a single page: "Hiển thị 1 - 3 trên tổng số 3  ◀ Trang 1 / 1 ▶". --}}
@php
    $total = $paginator->total();
    $from = $total === 0 ? 0 : $paginator->firstItem();
    $to = $total === 0 ? 0 : $paginator->lastItem();
    $lastPage = max(1, $paginator->lastPage());
@endphp
<nav role="navigation" aria-label="Phân trang" class="flex flex-wrap items-center justify-end gap-x-5 gap-y-2 px-4 py-3 text-xs text-slate-500">
    <span>Hiển thị {{ $from }} - {{ $to }} trên tổng số <strong class="text-slate-800">{{ $total }}</strong></span>
    <span class="inline-flex items-center gap-3">
        @if($paginator->onFirstPage())
            <span class="text-slate-300 cursor-not-allowed" aria-disabled="true" aria-label="Trang trước"><i class="fa-solid fa-caret-left text-base"></i></span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="text-slate-500 hover:text-sky-600" aria-label="Trang trước"><i class="fa-solid fa-caret-left text-base"></i></a>
        @endif
        <span>Trang {{ $paginator->currentPage() }} / {{ $lastPage }}</span>
        @if($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="text-slate-500 hover:text-sky-600" aria-label="Trang sau"><i class="fa-solid fa-caret-right text-base"></i></a>
        @else
            <span class="text-slate-300 cursor-not-allowed" aria-disabled="true" aria-label="Trang sau"><i class="fa-solid fa-caret-right text-base"></i></span>
        @endif
    </span>
</nav>
