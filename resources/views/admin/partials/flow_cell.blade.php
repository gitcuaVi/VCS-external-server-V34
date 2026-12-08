{{-- One number of a pipeline step. Linked only when the viewer may open the target page. --}}
@php
    $tones = [
        'slate' => 'text-slate-500 bg-white border-slate-200',
        'sky' => 'text-sky-600 bg-sky-50 border-sky-200',
        'amber' => 'text-amber-600 bg-amber-50 border-amber-200',
        'rose' => 'text-rose-600 bg-rose-50 border-rose-200',
        'emerald' => 'text-emerald-600 bg-emerald-50 border-emerald-200',
    ];
    $badge = $tones[($tone === 'rose' && $value === 0) ? 'slate' : $tone];
    $tag = $href ? 'a' : 'div';
@endphp
<{{ $tag }} @if($href) href="{{ $href }}" @endif title="{{ $hint }}"
    class="flex items-center justify-between p-2.5 bg-slate-50/80 rounded-lg border border-slate-200 {{ $href ? 'hover:bg-slate-100/80 cursor-pointer' : '' }} transition-colors">
    <span class="text-xs font-semibold text-slate-700 truncate">{{ $label }}</span>
    <span class="text-xs font-bold font-mono ml-1 px-1.5 py-0.5 rounded border {{ $badge }}">{{ $value }}</span>
</{{ $tag }}>
