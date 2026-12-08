@php
    $canManage = in_array(session('admin_role'), ['super_admin', 'sla_manager'], true);
    // Cell popups exist only for roles that may use the actions inside them.
    $m = fn (string $target) => $canManage ? $target : null;
@endphp
<div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
    <div class="bg-white border border-slate-200/80 rounded-xl p-5 shadow-xs">
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-base font-bold text-slate-900 flex items-center space-x-2 min-w-0">
                <i class="fa-solid fa-calculator text-emerald-600 flex-shrink-0"></i>
                <span class="truncate" title="Worker ticket-logic tính SLA cho từng event">Tính toán SLA</span>
            </h2>
            @if($canManage)
                <button onclick="openPipelineModal('logic', 'blocked')" class="bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold px-3 py-1.5 rounded-lg transition-colors flex items-center space-x-1.5 shadow-xs flex-shrink-0">
                    <i class="fa-solid fa-list-check"></i>
                    <span>Xem chi tiết</span>
                </button>
            @endif
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5">
            @include('admin.partials.flow_cell', ['label' => '1. Chờ xử lý', 'value' => $logicCounts['pending'], 'tone' => 'slate', 'hint' => 'Event đã lưu, chưa đưa vào hàng đợi tính SLA', 'modal' => $m('logic:pending')])
            @include('admin.partials.flow_cell', ['label' => '2. Trong hàng đợi', 'value' => $logicCounts['queued'], 'tone' => 'sky', 'hint' => 'Event đang chờ worker ticket-logic', 'modal' => $m('logic:queued')])
            @include('admin.partials.flow_cell', ['label' => '3. Đang tính', 'value' => $logicCounts['processing'], 'tone' => 'amber', 'hint' => 'Worker đang tính SLA cho event', 'modal' => $m('logic:processing')])
            @include('admin.partials.flow_cell', ['label' => '4. Event lỗi', 'value' => $logicCounts['failed'], 'tone' => 'rose', 'hint' => 'Event lỗi sau 4 lần thử', 'modal' => $m('logic:blocked')])
            @include('admin.partials.flow_cell', ['label' => '5. Ticket bị chặn', 'value' => $logicCounts['blocked_tickets'], 'tone' => 'rose', 'hint' => 'Ticket ngừng tính SLA vì có event lỗi', 'modal' => $m('logic:blocked')])
        </div>
    </div>

    <div class="bg-white border border-slate-200/80 rounded-xl p-5 shadow-xs">
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-base font-bold text-slate-900 flex items-center space-x-2 min-w-0">
                <i class="fa-solid fa-rotate text-sky-600 flex-shrink-0"></i>
                <span class="truncate" title="Lệnh server gửi lên Freshdesk">Cập nhật lên Freshdesk</span>
            </h2>
            @if($canManage)
                <button onclick="openPipelineModal('outbound', 'failed')" class="bg-sky-600 hover:bg-sky-700 text-white text-xs font-semibold px-3 py-1.5 rounded-lg transition-colors flex items-center space-x-1.5 shadow-xs flex-shrink-0">
                    <i class="fa-solid fa-list-check"></i>
                    <span>Xem chi tiết</span>
                </button>
            @endif
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5">
            @include('admin.partials.flow_cell', ['label' => '1. Chờ gửi', 'value' => $outboundCounts['waiting'], 'tone' => 'slate', 'hint' => 'Lệnh mới, chưa gửi lần nào', 'modal' => $m('outbound:waiting')])
            @include('admin.partials.flow_cell', ['label' => '2. Đang retry', 'value' => $outboundCounts['retrying'], 'tone' => 'amber', 'hint' => 'Lệnh đã lỗi tạm thời, đang chờ thử lại', 'modal' => $m('outbound:retrying')])
            @include('admin.partials.flow_cell', ['label' => '3. Đang xử lý', 'value' => $outboundCounts['running'], 'tone' => 'sky', 'hint' => 'Lệnh đang được gửi lên Freshdesk', 'modal' => $m('outbound:running')])
            @include('admin.partials.flow_cell', ['label' => '4. Failed', 'value' => $outboundCounts['failed'], 'tone' => 'rose', 'hint' => 'Lệnh đã dừng', 'modal' => $m('outbound:failed')])
            @include('admin.partials.flow_cell', ['label' => '5. Ngừng đồng bộ', 'value' => $outboundCounts['suspended'], 'tone' => 'amber', 'hint' => 'Ticket Freshdesk từ chối cập nhật (404/405) hoặc bị dừng thủ công', 'modal' => $m('outbound:suspended')])
            @include('admin.partials.flow_cell', ['label' => '6. Hoàn tất 24 giờ', 'value' => $outboundCounts['completed_24h'], 'tone' => 'emerald', 'hint' => 'Lệnh gửi thành công trong 24 giờ qua', 'modal' => $m('outbound:completed')])
        </div>
    </div>
</div>

@if($canManage)
    <div id="pipeline-modal" class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs hidden items-center justify-center p-4 md:p-6">
        <div class="bg-white border border-slate-200 rounded-2xl w-full max-w-6xl max-h-[90vh] shadow-2xl overflow-hidden flex flex-col">
            <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between bg-slate-50 flex-shrink-0">
                <h3 id="pipeline-title" class="text-xl font-bold text-slate-900 tracking-tight"></h3>
                <button onclick="closePipelineModal()" class="w-9 h-9 rounded-xl bg-slate-200/80 hover:bg-slate-300 text-slate-600 hover:text-slate-900 flex items-center justify-center transition-colors shadow-xs">
                    <i class="fa-solid fa-xmark text-lg"></i>
                </button>
            </div>
            <div id="pipeline-tabs" class="flex border-b border-slate-200 bg-slate-100 px-6 gap-2 pt-3 flex-shrink-0 overflow-x-auto"></div>
            <div id="pipeline-message" class="hidden mx-6 mt-4 rounded-lg px-4 py-2.5 text-xs font-semibold"></div>
            <div id="pipeline-body" class="p-6 overflow-y-auto"></div>
        </div>
    </div>

    <script>
        const PIPELINE = {
            logic: {
                title: 'Tính toán SLA',
                tabs: [['pending', 'Chờ xử lý'], ['queued', 'Trong hàng đợi'], ['processing', 'Đang tính'], ['blocked', 'Ticket bị chặn']],
            },
            outbound: {
                title: 'Cập nhật lên Freshdesk',
                tabs: [['waiting', 'Chờ gửi'], ['retrying', 'Đang retry'], ['running', 'Đang xử lý'], ['failed', 'Failed'], ['suspended', 'Ngừng đồng bộ'], ['completed', 'Hoàn tất 24 giờ']],
            },
        };
        const pipelineState = { step: null, tab: null, changed: false };
        const pipelineRowsUrl = (step, tab) => @json(url('/admin/pipeline')) + '/' + step + '/' + tab;

        function openPipelineModal(step, tab) {
            pipelineState.step = step;
            document.getElementById('pipeline-title').textContent = PIPELINE[step].title;
            const modal = document.getElementById('pipeline-modal');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            showPipelineTab(tab);
        }

        function closePipelineModal() {
            const modal = document.getElementById('pipeline-modal');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            // Counts on the dashboard are stale after an action: reload once on close.
            if (pipelineState.changed) {
                window.location.reload();
            }
        }

        function showPipelineTab(tab) {
            pipelineState.tab = tab;
            const container = document.getElementById('pipeline-tabs');
            container.innerHTML = '';
            PIPELINE[pipelineState.step].tabs.forEach(([id, label]) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = label;
                button.className = 'px-4 py-2 text-xs font-bold rounded-t-lg whitespace-nowrap ' +
                    (id === tab ? 'bg-white text-sky-600 border border-b-0 border-slate-200' : 'text-slate-500 hover:text-slate-800');
                button.onclick = () => showPipelineTab(id);
                container.appendChild(button);
            });
            loadPipelineRows();
        }

        async function loadPipelineRows() {
            const body = document.getElementById('pipeline-body');
            body.innerHTML = '<div class="text-center py-12 text-slate-500 text-sm"><i class="fa-solid fa-circle-notch fa-spin text-sky-600 mr-2"></i>Đang tải...</div>';
            try {
                const response = await fetch(pipelineRowsUrl(pipelineState.step, pipelineState.tab), {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                });
                body.innerHTML = response.ok ? await response.text() : '<div class="text-center py-12 text-rose-600 text-sm">Không tải được dữ liệu.</div>';
            } catch (error) {
                body.innerHTML = '<div class="text-center py-12 text-rose-600 text-sm">Không tải được dữ liệu.</div>';
            }
        }

        function showPipelineMessage(ok, text) {
            const box = document.getElementById('pipeline-message');
            box.textContent = text;
            box.className = 'mx-6 mt-4 rounded-lg px-4 py-2.5 text-xs font-semibold border ' +
                (ok ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-rose-50 border-rose-200 text-rose-800');
        }

        document.getElementById('pipeline-body').addEventListener('click', async (event) => {
            const button = event.target.closest('[data-post]');
            if (!button || button.disabled) {
                return;
            }
            if (button.dataset.confirm && !window.confirm(button.dataset.confirm)) {
                return;
            }
            button.disabled = true;
            try {
                const response = await fetch(button.dataset.post, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json',
                    },
                });
                const result = await response.json().catch(() => ({ ok: false, message: 'Thao tác thất bại (mã ' + response.status + ').' }));
                showPipelineMessage(result.ok === true, result.message || 'Thao tác thất bại.');
                if (result.ok === true) {
                    pipelineState.changed = true;
                }
            } catch (error) {
                showPipelineMessage(false, 'Không gửi được yêu cầu.');
            }
            loadPipelineRows();
        });
    </script>
@endif
