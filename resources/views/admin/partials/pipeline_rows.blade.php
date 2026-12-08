@php
    $tz = config('app.display_timezone');
    $fmt = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value, config('app.timezone'))->timezone($tz)->format('H:i d/m/Y') : '—';
    $moreUrl = $step === 'logic'
        ? route('admin.blocked.index')
        : ($tab === 'suspended'
            ? route('admin.suspended.index')
            : route('admin.outbound.index', ['state' => ['waiting' => 'ready', 'retrying' => 'retrying', 'running' => 'processing', 'failed' => 'failed', 'completed' => 'completed'][$tab]]));
    $btn = 'font-semibold px-3 py-1.5 rounded-lg transition-colors text-white';
@endphp

<div class="bg-white border border-slate-200/80 rounded-xl shadow-xs overflow-x-auto">
    <table class="min-w-full text-xs">
        <thead class="bg-slate-50 text-left text-[11px] font-bold text-slate-500 uppercase tracking-wider">
            <tr>
                <th class="px-4 py-3">Ticket</th>
                @if($step === 'logic' && $tab !== 'blocked')
                    <th class="px-4 py-3">Loại event</th>
                    <th class="px-4 py-3 whitespace-nowrap">Nhận lúc</th>
                    <th class="px-4 py-3 whitespace-nowrap">Lần thử</th>
                @elseif($step === 'logic')
                    <th class="px-4 py-3 whitespace-nowrap">Event lỗi</th>
                    <th class="px-4 py-3">Lỗi</th>
                    <th class="px-4 py-3 whitespace-nowrap">Từ lúc</th>
                    <th class="px-4 py-3"></th>
                @elseif($tab === 'suspended')
                    <th class="px-4 py-3">Lý do</th>
                    <th class="px-4 py-3 whitespace-nowrap">Mã Freshdesk</th>
                    <th class="px-4 py-3">Bởi</th>
                    <th class="px-4 py-3 whitespace-nowrap">Từ lúc</th>
                    <th class="px-4 py-3"></th>
                @else
                    <th class="px-4 py-3">Loại</th>
                    <th class="px-4 py-3">Lỗi gần nhất</th>
                    <th class="px-4 py-3 whitespace-nowrap">Lần thử</th>
                    <th class="px-4 py-3 whitespace-nowrap">Cập nhật</th>
                    <th class="px-4 py-3"></th>
                @endif
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            @forelse($items as $item)
                <tr class="hover:bg-slate-50/60">
                    <td class="px-4 py-3 font-mono font-semibold text-slate-900">{{ $item->ticket_id }}</td>

                    @if($step === 'logic' && $tab !== 'blocked')
                        <td class="px-4 py-3 text-slate-700 font-mono">{{ $item->event_type }}</td>
                        <td class="px-4 py-3 whitespace-nowrap text-slate-600">{{ $fmt($item->received_at) }}</td>
                        <td class="px-4 py-3 text-slate-600">{{ $item->attempt_count }}</td>
                    @elseif($step === 'logic')
                        <td class="px-4 py-3">
                            <span class="inline-flex items-center rounded-full bg-rose-50 border border-rose-200 text-rose-700 font-semibold px-2.5 py-0.5">{{ $item->failed_count }}</span>
                        </td>
                        <td class="px-4 py-3 text-slate-600 max-w-md break-words" title="{{ $item->last_error }}">{{ \Illuminate\Support\Str::limit((string) $item->last_error, 220) }}</td>
                        <td class="px-4 py-3 whitespace-nowrap text-slate-600">{{ $fmt($item->first_event_at) }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            @if($item->replay_locked)
                                <span class="text-[11px] text-slate-400" title="Cần đội phát triển xử lý">Đang replay</span>
                            @else
                                <button type="button" data-post="{{ route('admin.blocked.unblock', $item->ticket_id) }}"
                                    data-confirm="Thử lại ticket {{ $item->ticket_id }}? {{ $item->failed_count }} event lỗi sẽ được tính lại. Hãy chắc chắn đã sửa nguyên nhân lỗi."
                                    class="bg-amber-600 hover:bg-amber-700 {{ $btn }}">
                                    <i class="fa-solid fa-rotate-right mr-1"></i> Thử lại
                                </button>
                            @endif
                        </td>
                    @elseif($tab === 'suspended')
                        <td class="px-4 py-3 text-slate-600 max-w-md break-words">{{ $item->reason }}</td>
                        <td class="px-4 py-3 font-mono text-slate-600">{{ $item->http_status ?? '—' }}</td>
                        <td class="px-4 py-3 text-slate-600">{{ $item->suspended_by }}</td>
                        <td class="px-4 py-3 whitespace-nowrap text-slate-600">{{ $fmt($item->suspended_at) }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            <button type="button" data-post="{{ route('admin.suspended.resume', $item->ticket_id) }}"
                                data-confirm="Bật lại đồng bộ ticket {{ $item->ticket_id }}? Hệ thống sẽ gửi một lần sync SLA."
                                class="bg-emerald-600 hover:bg-emerald-700 {{ $btn }}">
                                <i class="fa-solid fa-play mr-1"></i> Bật lại
                            </button>
                        </td>
                    @else
                        <td class="px-4 py-3 text-slate-700 font-mono">{{ $item->operation_type }}</td>
                        <td class="px-4 py-3 text-slate-600 max-w-md break-words" title="{{ $item->last_error }}">{{ \Illuminate\Support\Str::limit((string) $item->last_error, 220) }}</td>
                        <td class="px-4 py-3 whitespace-nowrap text-slate-600">
                            {{ $item->attempt_count }}
                            @if($item->state === 'ready' && $item->last_error && $item->available_at)
                                <span class="block text-[11px] text-amber-600">thử tiếp {{ $fmt($item->available_at) }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap text-slate-600">{{ $fmt($item->updated_at) }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            @if($item->state === 'ready')
                                <button type="button" data-post="{{ route('admin.outbound.stop', $item->operation_id) }}"
                                    data-confirm="Dừng {{ $item->operation_type }} của ticket {{ $item->ticket_id }}? Lệnh sẽ chuyển sang Failed và có thể chạy lại."
                                    class="bg-rose-600 hover:bg-rose-700 {{ $btn }}">
                                    <i class="fa-solid fa-stop mr-1"></i> Dừng
                                </button>
                            @elseif($item->state === 'failed' && $item->operation_type === 'sync_sla')
                                <button type="button" data-post="{{ route('admin.outbound.resync', $item->ticket_id) }}"
                                    data-confirm="Sync lại ticket {{ $item->ticket_id }} lên Freshdesk?"
                                    class="bg-sky-600 hover:bg-sky-700 {{ $btn }}">
                                    <i class="fa-solid fa-rotate mr-1"></i> Sync lại
                                </button>
                            @elseif(isset($retryableIds[$item->operation_id]))
                                <button type="button" data-post="{{ route('admin.outbound.retry', $item->operation_id) }}"
                                    data-confirm="Chạy lại {{ $item->operation_type }} cho ticket {{ $item->ticket_id }}?"
                                    class="bg-amber-600 hover:bg-amber-700 {{ $btn }}">
                                    <i class="fa-solid fa-play mr-1"></i> Chạy lại
                                </button>
                            @elseif($item->state === 'failed' && in_array($item->operation_type, \App\Services\Queue\OutboundRetryService::RETRYABLE_COMMANDS, true))
                                <span class="text-[11px] text-slate-400" title="Ticket đã có lệnh cùng loại mới hơn">Đã có lệnh mới hơn</span>
                            @endif
                        </td>
                    @endif
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="px-4 py-10 text-center text-slate-500">
                        <i class="fa-solid fa-circle-check text-emerald-500 text-lg block mb-2"></i>
                        Không có mục nào.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="flex items-center justify-between mt-3 text-[11px] text-slate-500">
    <span>Hiện {{ count($items) }} / {{ $total }} mục</span>
    <a href="{{ $moreUrl }}" class="font-semibold text-sky-600 hover:text-sky-800">Mở trang đầy đủ &rarr;</a>
</div>
