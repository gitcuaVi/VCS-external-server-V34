@extends('admin.layout')

@section('title', 'Cấu hình')

@section('content')
<div class="space-y-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900 tracking-tight">Cấu hình hệ thống</h1>
        <p class="text-xs text-slate-500 mt-1">
            Chỉnh các giá trị vận hành thay cho việc sửa .env. Lưu xong các worker áp dụng trong vòng 15 giây, không cần restart hay xin hạ tầng.
        </p>
    </div>

    <div class="rounded-xl border border-amber-200 bg-amber-50 px-5 py-4 text-xs text-amber-900 space-y-1">
        <div class="font-bold"><i class="fa-solid fa-triangle-exclamation mr-1"></i> Lưu ý</div>
        <ul class="list-disc pl-5 space-y-1">
            <li>Giá trị ở đây <strong>ghi đè</strong> giá trị trong .env. Nút "Mặc định" đưa về giá trị .env.</li>
            <li>Mật khẩu, API key và địa chỉ máy chủ không nằm ở đây, vẫn do hạ tầng quản lý trong .env.</li>
            <li>Mọi thay đổi được ghi vào nhật ký audit (ai, giá trị cũ, giá trị mới).</li>
        </ul>
    </div>

    <form id="settings-form" method="POST" action="{{ route('admin.settings.update') }}" class="space-y-6">
        @csrf
        @method('PUT')

        @foreach($groups as $groupName => $rows)
            <section class="bg-white border border-slate-200/80 rounded-xl shadow-xs overflow-hidden">
                <h2 class="px-5 py-3 bg-slate-50 border-b border-slate-200 text-xs font-bold text-slate-600 uppercase tracking-wider">{{ $groupName }}</h2>
                <div class="divide-y divide-slate-100">
                    @foreach($rows as $row)
                        <div class="px-5 py-4 grid grid-cols-1 lg:grid-cols-3 gap-3 items-start">
                            <div class="lg:col-span-2">
                                <label for="s-{{ $loop->parent->index }}-{{ $loop->index }}" class="text-sm font-semibold text-slate-900">{{ $row['label'] }}</label>
                                @if($row['overridden'])
                                    <span class="ml-2 inline-flex items-center rounded-full bg-sky-50 border border-sky-200 text-sky-700 text-[10px] font-bold px-2 py-0.5">Đã ghi đè</span>
                                @endif
                                <p class="text-xs text-slate-500 mt-1">{{ $row['help'] }}</p>
                                <p class="text-[11px] text-slate-400 mt-1 font-mono">
                                    Mặc định (.env):
                                    @if($row['type'] === 'bool')
                                        {{ $row['default'] ? 'Bật' : 'Tắt' }}
                                    @else
                                        {{ $row['default'] === null ? '(trống)' : $row['default'] }}{{ isset($row['unit']) ? ' '.$row['unit'] : '' }}
                                    @endif
                                    @if($row['overridden'] && $row['updated_by'])
                                        · sửa bởi {{ $row['updated_by'] }}
                                    @endif
                                </p>
                            </div>
                            <div class="flex items-center space-x-2">
                                @if($row['type'] === 'bool')
                                    <input type="hidden" name="settings[{{ $row['key'] }}]" value="0">
                                    <label class="inline-flex items-center space-x-2 text-xs font-semibold text-slate-700">
                                        <input id="s-{{ $loop->parent->index }}-{{ $loop->index }}" type="checkbox" name="settings[{{ $row['key'] }}]" value="1" @checked($row['current'])
                                            class="h-4 w-4 rounded border-slate-300 text-sky-600 focus:ring-sky-500">
                                        <span>Bật</span>
                                    </label>
                                @else
                                    <input id="s-{{ $loop->parent->index }}-{{ $loop->index }}" type="number" name="settings[{{ $row['key'] }}]" value="{{ $row['current'] }}"
                                        min="{{ $row['min'] }}" max="{{ $row['max'] }}"
                                        @if($row['type'] === 'nullable_int') placeholder="(dùng group mặc định)" @endif
                                        class="w-full bg-slate-50 border border-slate-200 rounded-lg px-3 py-1.5 text-xs text-slate-800 focus:outline-none focus:ring-2 focus:ring-sky-500 font-medium">
                                @endif
                                @if($row['overridden'])
                                    <button type="submit" form="reset-form" name="key" value="{{ $row['key'] }}"
                                        class="whitespace-nowrap bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold px-3 py-1.5 rounded-lg border border-slate-200 transition-colors"
                                        onclick="return confirm('Khôi phục giá trị mặc định (.env) cho cấu hình này?')">
                                        Mặc định
                                    </button>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endforeach

        <div class="flex justify-end">
            <button type="submit" class="bg-sky-600 hover:bg-sky-700 text-white text-xs font-semibold px-5 py-2.5 rounded-lg transition-colors shadow-xs"
                onclick="return confirm('Lưu cấu hình? Thay đổi có hiệu lực cho cả hệ thống trong vòng 15 giây.')">
                <i class="fa-solid fa-floppy-disk mr-1"></i> Lưu cấu hình
            </button>
        </div>
    </form>

    <form id="reset-form" method="POST" action="{{ route('admin.settings.reset') }}">
        @csrf
    </form>
</div>
@endsection
