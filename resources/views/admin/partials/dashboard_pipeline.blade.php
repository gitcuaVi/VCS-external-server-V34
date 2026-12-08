@php
    $canManage = in_array(session('admin_role'), ['super_admin', 'sla_manager'], true);
    // Every admin may watch in the popup; only managers get action buttons inside it (server side).
    $m = fn (string $target) => $target;
@endphp
<div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
    <div class="bg-white border border-slate-200/80 rounded-xl p-5 shadow-xs">
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-base font-bold text-slate-900 flex items-center space-x-2 min-w-0">
                <i class="fa-solid fa-calculator text-emerald-600 flex-shrink-0"></i>
                <span class="truncate" title="Hệ thống tính SLA cho từng sự kiện của ticket">Tính toán SLA</span>
            </h2>
            <button onclick="openPipelineModal('logic', 'blocked')" class="bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold px-3 py-1.5 rounded-lg transition-colors flex items-center space-x-1.5 shadow-xs flex-shrink-0">
                <i class="fa-solid fa-list-check"></i>
                <span>Xem chi tiết</span>
            </button>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5">
            @include('admin.partials.flow_cell', ['label' => '1. Chờ xử lý', 'value' => $logicCounts['pending'], 'tone' => 'slate', 'hint' => 'Sự kiện đã lưu, chưa đưa vào hàng đợi tính SLA', 'modal' => $m('logic:pending')])
            @include('admin.partials.flow_cell', ['label' => '2. Trong hàng đợi', 'value' => $logicCounts['queued'], 'tone' => 'sky', 'hint' => 'Sự kiện đang chờ được tính SLA', 'modal' => $m('logic:queued')])
            @include('admin.partials.flow_cell', ['label' => '3. Đang tính', 'value' => $logicCounts['processing'], 'tone' => 'amber', 'hint' => 'Hệ thống đang tính SLA cho sự kiện', 'modal' => $m('logic:processing')])
            @include('admin.partials.flow_cell', ['label' => '4. Sự kiện lỗi', 'value' => $logicCounts['failed'], 'tone' => 'rose', 'hint' => 'Sự kiện lỗi sau 4 lần thử', 'modal' => $m('logic:blocked')])
            @include('admin.partials.flow_cell', ['label' => '5. Ticket bị chặn', 'value' => $logicCounts['blocked_tickets'], 'tone' => 'rose', 'hint' => 'Ticket ngừng tính SLA vì có sự kiện lỗi', 'modal' => $m('logic:blocked')])
        </div>
    </div>

    <div class="bg-white border border-slate-200/80 rounded-xl p-5 shadow-xs">
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-base font-bold text-slate-900 flex items-center space-x-2 min-w-0">
                <i class="fa-solid fa-rotate text-sky-600 flex-shrink-0"></i>
                <span class="truncate" title="Lệnh server gửi lên Freshdesk">Cập nhật lên Freshdesk</span>
            </h2>
            <button onclick="openPipelineModal('outbound', 'failed')" class="bg-sky-600 hover:bg-sky-700 text-white text-xs font-semibold px-3 py-1.5 rounded-lg transition-colors flex items-center space-x-1.5 shadow-xs flex-shrink-0">
                <i class="fa-solid fa-list-check"></i>
                <span>Xem chi tiết</span>
            </button>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5">
            @include('admin.partials.flow_cell', ['label' => '1. Chờ gửi', 'value' => $outboundCounts['waiting'], 'tone' => 'slate', 'hint' => 'Lệnh mới, chưa gửi lần nào', 'modal' => $m('outbound:waiting')])
            @include('admin.partials.flow_cell', ['label' => '2. Đang thử lại', 'value' => $outboundCounts['retrying'], 'tone' => 'amber', 'hint' => 'Lệnh đã lỗi tạm thời, đang chờ thử lại', 'modal' => $m('outbound:retrying')])
            @include('admin.partials.flow_cell', ['label' => '3. Đang xử lý', 'value' => $outboundCounts['running'], 'tone' => 'sky', 'hint' => 'Lệnh đang được gửi lên Freshdesk', 'modal' => $m('outbound:running')])
            @include('admin.partials.flow_cell', ['label' => '4. Thất bại', 'value' => $outboundCounts['failed'], 'tone' => 'rose', 'hint' => 'Lệnh đã ngừng gửi vì thất bại', 'modal' => $m('outbound:failed')])
            @include('admin.partials.flow_cell', ['label' => '5. Ngừng đồng bộ', 'value' => $outboundCounts['suspended'], 'tone' => 'amber', 'hint' => 'Ticket Freshdesk từ chối cập nhật (404/405) hoặc bị dừng thủ công', 'modal' => $m('outbound:suspended')])
            @include('admin.partials.flow_cell', ['label' => '6. Hoàn tất 24 giờ', 'value' => $outboundCounts['completed_24h'], 'tone' => 'emerald', 'hint' => 'Lệnh gửi thành công trong 24 giờ qua', 'modal' => $m('outbound:completed')])
        </div>
    </div>
</div>


@include('admin.partials.pipeline_modal', ['canManage' => $canManage])
