{{-- Detail popup for the dashboard's "Tính toán SLA" and "Cập nhật lên Freshdesk" steps. Same layout as the spool browser: tabs on top, list on the left, detail and actions on the right. --}}
<div id="pipeline-modal" class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs hidden items-center justify-center p-4 md:p-6">
    <div class="bg-white border border-slate-200 rounded-2xl w-full max-w-7xl h-[90vh] shadow-2xl overflow-hidden flex flex-col">
        <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between bg-slate-50 flex-shrink-0">
            <div class="flex items-center space-x-3">
                <div id="pipeline-icon-box" class="w-10 h-10 rounded-xl border flex items-center justify-center">
                    <i id="pipeline-icon" class="fa-solid text-xl"></i>
                </div>
                <div>
                    <h3 id="pipeline-title" class="text-xl font-bold text-slate-900 tracking-tight"></h3>
                    <p id="pipeline-source" class="text-xs text-slate-500 font-mono"></p>
                </div>
            </div>
            <button onclick="closePipelineModal()" class="w-9 h-9 rounded-xl bg-slate-200/80 hover:bg-slate-300 text-slate-600 hover:text-slate-900 flex items-center justify-center transition-colors shadow-xs">
                <i class="fa-solid fa-xmark text-lg"></i>
            </button>
        </div>

        <div id="pipeline-tabs" class="flex border-b border-slate-200 bg-slate-100 px-6 gap-2 pt-3 flex-shrink-0 overflow-x-auto"></div>

        <form id="pipeline-ticket-filter" onsubmit="applyPipelineTicketFilter(event)" class="flex items-center gap-2 px-6 py-3 border-b border-slate-200 bg-white flex-shrink-0 flex-wrap">
            <label for="pipeline-ticket-input" class="text-xs font-bold text-slate-600">Ticket ID</label>
            <div class="relative">
                <i class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-xs"></i>
                <input id="pipeline-ticket-input" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="18" autocomplete="off"
                    placeholder="VD: 19895"
                    class="w-44 pl-8 pr-3 py-1.5 text-sm font-mono rounded-lg border border-slate-300 focus:border-sky-500 focus:ring-2 focus:ring-sky-200 outline-none">
            </div>
            <button type="submit" class="bg-sky-600 hover:bg-sky-700 text-white text-xs font-semibold px-3.5 py-1.5 rounded-lg transition-colors shadow-xs">
                <i class="fa-solid fa-filter mr-1"></i> Tìm
            </button>
            <button type="button" id="pipeline-ticket-clear" onclick="clearPipelineTicketFilter()" class="hidden text-xs font-semibold text-slate-600 hover:text-slate-900 px-3 py-1.5 rounded-lg border border-slate-200 hover:bg-slate-50 transition-colors">
                Xoá lọc
            </button>
            <span id="pipeline-ticket-note" class="text-[11px] text-slate-500"></span>
        </form>

        <div class="flex-1 flex min-h-0 divide-x divide-slate-200">
            <div class="w-1/3 p-4 overflow-y-auto bg-slate-50/60 flex flex-col">
                <div id="pipeline-tab-actions" class="hidden mb-3 flex-wrap gap-2"></div>
                <div id="pipeline-loading" class="text-center py-12 text-slate-500 text-sm flex items-center justify-center space-x-2">
                    <i class="fa-solid fa-circle-notch fa-spin text-sky-600 text-lg"></i>
                    <span class="font-medium">Đang tải danh sách...</span>
                </div>
                <div id="pipeline-empty" class="hidden text-center py-12 px-4">
                    <div class="w-12 h-12 rounded-2xl bg-slate-100 border border-slate-200/80 flex items-center justify-center text-slate-400 mx-auto mb-3 shadow-xs">
                        <i class="fa-solid fa-inbox text-xl"></i>
                    </div>
                    <h4 class="text-xs font-bold text-slate-700 mb-1">Không có mục nào</h4>
                    <p class="text-[11px] text-slate-400 leading-relaxed max-w-[200px] mx-auto">Bước này hiện không có mục nào cần xử lý.</p>
                </div>
                <div id="pipeline-list" class="space-y-2 font-mono text-xs"></div>
                <div id="pipeline-footer" class="hidden mt-3 pt-3 border-t border-slate-200 text-[11px] text-slate-500 space-y-2">
                    <div class="flex flex-wrap items-center justify-end gap-x-4 gap-y-1">
                        <span id="pipeline-count"></span>
                        <span class="inline-flex items-center gap-2">
                            <button type="button" id="pipeline-prev" onclick="goToPipelinePage(-1)" aria-label="Trang trước" class="text-slate-500 hover:text-sky-600 disabled:text-slate-300 disabled:cursor-not-allowed">
                                <i class="fa-solid fa-caret-left text-base"></i>
                            </button>
                            <span id="pipeline-page"></span>
                            <button type="button" id="pipeline-next" onclick="goToPipelinePage(1)" aria-label="Trang sau" class="text-slate-500 hover:text-sky-600 disabled:text-slate-300 disabled:cursor-not-allowed">
                                <i class="fa-solid fa-caret-right text-base"></i>
                            </button>
                        </span>
                    </div>
                    <div class="text-right">
                        <a id="pipeline-more" href="#" class="font-semibold text-sky-600 hover:text-sky-800">Mở trang đầy đủ &rarr;</a>
                    </div>
                </div>
            </div>

            <div class="w-2/3 p-5 overflow-y-auto flex flex-col bg-slate-50/70">
                <div id="pipeline-message" class="hidden mb-4 rounded-xl border px-4 py-2.5 text-xs font-semibold"></div>
                <div id="pipeline-detail-header" class="mb-4 hidden items-center justify-between p-3 bg-white border border-slate-200 rounded-xl shadow-xs">
                    <div class="flex items-center space-x-2.5 min-w-0">
                        <i class="fa-solid fa-ticket text-sky-600 text-base flex-shrink-0"></i>
                        <span id="pipeline-detail-title" class="font-mono text-xs font-bold text-slate-800 truncate"></span>
                    </div>
                    <div class="flex items-center space-x-2 flex-shrink-0">
                        <span id="pipeline-detail-badge" class="text-xs px-3 py-1 rounded-full font-bold border"></span>
                        <div id="pipeline-actions" class="flex items-center space-x-2"></div>
                    </div>
                </div>
                <div id="pipeline-placeholder" class="flex-1 flex flex-col items-center justify-center text-slate-500 text-sm py-20 px-6">
                    <div class="w-16 h-16 rounded-2xl bg-white border border-slate-200 flex items-center justify-center text-sky-600 shadow-sm mb-4">
                        <i class="fa-solid fa-list-check text-2xl"></i>
                    </div>
                    <h4 class="text-sm font-bold text-slate-800 mb-1">Chi tiết và thao tác</h4>
                    <p class="text-xs text-slate-500 text-center max-w-sm leading-relaxed">
                        @if($canManage)
                            Chọn một mục từ danh sách bên trái để xem chi tiết lỗi và chạy thao tác Dừng hoặc Thử lại.
                        @else
                            Chọn một mục từ danh sách bên trái để xem chi tiết. Tài khoản của bạn chỉ có quyền giám sát.
                        @endif
                    </p>
                </div>
                <pre id="pipeline-detail" class="hidden flex-1 p-5 bg-slate-950 text-emerald-300 rounded-xl border border-slate-800 text-xs font-mono overflow-x-auto whitespace-pre-wrap leading-relaxed shadow-lg"></pre>
            </div>
        </div>
    </div>
</div>

<script>
    const PIPELINE = {
        logic: {
            title: 'Tính toán SLA',
            source: 'Tiến trình tính SLA · hàng đợi ticket-logic',
            icon: 'fa-calculator',
            iconBox: 'bg-emerald-50 border-emerald-200 text-emerald-600',
            tabs: [
                { id: 'pending', label: '1. Chờ xử lý', color: 'bg-slate-400', count: {{ $logicCounts['pending'] }} },
                { id: 'queued', label: '2. Trong hàng đợi', color: 'bg-sky-500', count: {{ $logicCounts['queued'] }} },
                { id: 'processing', label: '3. Đang tính', color: 'bg-amber-500', count: {{ $logicCounts['processing'] }} },
                { id: 'failed', label: '4. Sự kiện lỗi', color: 'bg-rose-500', count: {{ $logicCounts['failed'] }} },
                { id: 'blocked', label: '5. Ticket bị chặn', color: 'bg-rose-600', count: {{ $logicCounts['blocked_tickets'] }} },
            ],
        },
        outbound: {
            title: 'Cập nhật lên Freshdesk',
            source: 'Tiến trình gửi Freshdesk · hàng đợi freshdesk-outbound',
            icon: 'fa-rotate',
            iconBox: 'bg-sky-50 border-sky-200 text-sky-600',
            tabs: [
                { id: 'waiting', label: '1. Chờ gửi', color: 'bg-slate-400', count: {{ $outboundCounts['waiting'] }} },
                { id: 'retrying', label: '2. Đang thử lại', color: 'bg-amber-500', count: {{ $outboundCounts['retrying'] }} },
                { id: 'running', label: '3. Đang xử lý', color: 'bg-sky-500', count: {{ $outboundCounts['running'] }} },
                { id: 'failed', label: '4. Thất bại', color: 'bg-rose-500', count: {{ $outboundCounts['failed'] }} },
                { id: 'suspended', label: '5. Ngừng đồng bộ', color: 'bg-orange-500', count: {{ $outboundCounts['suspended'] }} },
                { id: 'completed', label: '6. Hoàn tất 24 giờ', color: 'bg-emerald-500', count: {{ $outboundCounts['completed_24h'] }} },
            ],
        },
    };
    const PIPELINE_TONES = {
        slate: 'bg-slate-50 text-slate-700 border-slate-200',
        sky: 'bg-sky-50 text-sky-700 border-sky-200',
        amber: 'bg-amber-50 text-amber-700 border-amber-200',
        rose: 'bg-rose-50 text-rose-700 border-rose-200',
        emerald: 'bg-emerald-50 text-emerald-700 border-emerald-200',
        violet: 'bg-violet-50 text-violet-700 border-violet-200',
    };
    const PIPELINE_BUTTONS = {
        rose: 'bg-rose-600 hover:bg-rose-700',
        amber: 'bg-amber-600 hover:bg-amber-700',
        sky: 'bg-sky-600 hover:bg-sky-700',
        emerald: 'bg-emerald-600 hover:bg-emerald-700',
        slate: 'bg-slate-600 hover:bg-slate-700',
    };
    const pipelineState = { step: null, tab: null, items: [], changed: false, page: 1, lastPage: 1, ticketId: '' };
    const pipelineRowsUrl = (step, tab, page, ticketId) => {
        const params = new URLSearchParams({ page });
        if (ticketId) {
            params.set('ticket_id', ticketId);
        }
        return @json(url('/admin/pipeline')) + '/' + step + '/' + tab + '?' + params.toString();
    };

    function openPipelineModal(step, tab) {
        const config = PIPELINE[step];
        pipelineState.step = step;
        pipelineState.ticketId = '';
        document.getElementById('pipeline-title').textContent = config.title;
        document.getElementById('pipeline-source').textContent = config.source;
        document.getElementById('pipeline-icon').className = 'fa-solid text-xl ' + config.icon;
        document.getElementById('pipeline-icon-box').className = 'w-10 h-10 rounded-xl border flex items-center justify-center ' + config.iconBox;
        document.getElementById('pipeline-ticket-input').value = '';
        updatePipelineTicketFilterUi(null);

        const modal = document.getElementById('pipeline-modal');
        modal.classList.remove('hidden');
        modal.classList.add('flex');
        renderPipelineTabs();
        switchPipelineTab(tab);
    }

    function updatePipelineTabCounts(ticketCounts) {
        if (!pipelineState.step) return;
        PIPELINE[pipelineState.step].tabs.forEach(tab => {
            const badge = document.getElementById('pipeline-tab-count-' + tab.id);
            if (!badge) return;
            const filtered = ticketCounts && Object.prototype.hasOwnProperty.call(ticketCounts, tab.id);
            badge.textContent = `(${filtered ? ticketCounts[tab.id] : tab.count})`;
            badge.classList.toggle('bg-sky-100', !!filtered);
            badge.classList.toggle('text-sky-700', !!filtered);
            badge.classList.toggle('bg-slate-200', !filtered);
            badge.classList.toggle('text-slate-700', !filtered);
        });
    }

    function updatePipelineTicketFilterUi(data) {
        const note = document.getElementById('pipeline-ticket-note');
        const clearBtn = document.getElementById('pipeline-ticket-clear');
        clearBtn.classList.toggle('hidden', pipelineState.ticketId === '');

        if (pipelineState.ticketId === '' || !data) {
            note.textContent = '';
            updatePipelineTabCounts(null);
            return;
        }

        updatePipelineTabCounts(data.ticket_counts);
        const total = Object.values(data.ticket_counts || {}).reduce((sum, n) => sum + n, 0);
        note.textContent = `Ticket ${pipelineState.ticketId}: ${total} mục trên tất cả các bước`;
    }

    function applyPipelineTicketFilter(event) {
        event.preventDefault();
        const input = document.getElementById('pipeline-ticket-input');
        const value = input.value.trim();
        if (value !== '' && !/^\d{1,18}$/.test(value)) {
            document.getElementById('pipeline-ticket-note').textContent = 'Ticket ID chỉ gồm chữ số.';
            input.focus();
            return;
        }
        pipelineState.ticketId = value;
        pipelineState.page = 1;
        loadPipelineRows(false);
    }

    function clearPipelineTicketFilter() {
        pipelineState.ticketId = '';
        pipelineState.page = 1;
        document.getElementById('pipeline-ticket-input').value = '';
        loadPipelineRows(false);
    }

    function closePipelineModal() {
        const modal = document.getElementById('pipeline-modal');
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        // The numbers on the dashboard are stale after an action: reload once on close.
        if (pipelineState.changed) {
            window.location.reload();
        }
    }

    function renderPipelineTabs() {
        const container = document.getElementById('pipeline-tabs');
        container.innerHTML = '';
        PIPELINE[pipelineState.step].tabs.forEach(tab => {
            const button = document.createElement('button');
            button.id = 'pipeline-tab-' + tab.id;
            button.onclick = () => switchPipelineTab(tab.id);
            button.className = 'px-3.5 py-2 text-xs font-bold rounded-t-xl transition-all border-b-2 border-transparent text-slate-500 hover:text-slate-900 flex items-center space-x-2 flex-shrink-0';
            button.innerHTML = `
                <span class="w-2 h-2 rounded-full ${tab.color}"></span>
                <span>${escapeHtml(tab.label)}</span>
                <span id="pipeline-tab-count-${tab.id}" class="px-2 py-0.5 rounded-full text-[10px] bg-slate-200 text-slate-700 font-mono font-bold">(${tab.count})</span>
            `;
            container.appendChild(button);
        });
    }

    function switchPipelineTab(tab) {
        pipelineState.tab = tab;
        pipelineState.page = 1;
        PIPELINE[pipelineState.step].tabs.forEach(item => {
            const button = document.getElementById('pipeline-tab-' + item.id);
            button.className = item.id === tab
                ? 'px-3.5 py-2 text-xs font-bold rounded-t-xl transition-all border-b-2 border-sky-600 text-sky-600 bg-white shadow-xs flex items-center space-x-2 flex-shrink-0'
                : 'px-3.5 py-2 text-xs font-bold rounded-t-xl transition-all border-b-2 border-transparent text-slate-500 hover:text-slate-900 flex items-center space-x-2 flex-shrink-0';
        });
        loadPipelineRows();
    }

    function resetPipelineDetail() {
        document.getElementById('pipeline-detail-header').classList.add('hidden');
        document.getElementById('pipeline-detail-header').classList.remove('flex');
        document.getElementById('pipeline-detail').classList.add('hidden');
        document.getElementById('pipeline-placeholder').classList.remove('hidden');
    }

    function loadPipelineRows(keepSelection) {
        const loading = document.getElementById('pipeline-loading');
        const empty = document.getElementById('pipeline-empty');
        const list = document.getElementById('pipeline-list');
        const footer = document.getElementById('pipeline-footer');
        const selectedKey = keepSelection ? pipelineState.selectedKey : null;

        loading.classList.remove('hidden');
        empty.classList.add('hidden');
        footer.classList.add('hidden');
        list.innerHTML = '';
        renderPipelineTabActions([]);
        if (!keepSelection) {
            pipelineState.selectedKey = null;
            resetPipelineDetail();
        }

        fetch(pipelineRowsUrl(pipelineState.step, pipelineState.tab, pipelineState.page, pipelineState.ticketId), {
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
        })
            .then(res => {
                if (res.status === 401 || res.status === 419) {
                    window.location.reload();
                    return null;
                }
                if (!res.ok) {
                    throw new Error('Tải dữ liệu thất bại (' + res.status + ')');
                }
                return res.json();
            })
            .then(data => {
                if (!data) return;
                loading.classList.add('hidden');
                updatePipelineTicketFilterUi(data);
                pipelineState.items = data.items;
                renderPipelineTabActions(data.tab_actions || []);

                // The last row of a page was handled: step back to the page before it.
                if (data.items.length === 0 && pipelineState.page > 1) {
                    pipelineState.page = Math.max(1, data.last_page);
                    loadPipelineRows(false);
                    return;
                }
                pipelineState.page = data.page;
                pipelineState.lastPage = data.last_page;
                renderPipelineFooter(data);

                if (data.items.length === 0) {
                    const filtering = pipelineState.ticketId !== '';
                    empty.innerHTML = `
                        <div class="w-12 h-12 rounded-2xl bg-slate-100 border border-slate-200/80 flex items-center justify-center text-slate-400 mx-auto mb-3 shadow-xs">
                            <i class="fa-solid fa-inbox text-xl"></i>
                        </div>
                        <h4 class="text-xs font-bold text-slate-700 mb-1">${filtering ? 'Không có mục nào của ticket này' : 'Không có mục nào'}</h4>
                        <p class="text-[11px] text-slate-400 leading-relaxed max-w-[220px] mx-auto">${filtering
                            ? `Bước này không có mục nào của ticket ${escapeHtml(pipelineState.ticketId)}. Xem số trên các tab để biết ticket đang nằm ở bước nào.`
                            : 'Bước này hiện không có mục nào cần xử lý.'}</p>
                    `;
                    empty.classList.remove('hidden');
                    resetPipelineDetail();
                    return;
                }

                data.items.forEach(item => list.appendChild(buildPipelineCard(item)));

                const selected = data.items.find(item => item.key === selectedKey);
                if (selected) {
                    selectPipelineItem(selected);
                } else if (keepSelection) {
                    resetPipelineDetail();
                }
            })
            .catch(() => {
                loading.classList.add('hidden');
                empty.innerHTML = `
                    <div class="w-12 h-12 rounded-2xl bg-amber-50 border border-amber-200 flex items-center justify-center text-amber-500 mx-auto mb-3 shadow-xs">
                        <i class="fa-solid fa-circle-exclamation text-xl"></i>
                    </div>
                    <h4 class="text-xs font-bold text-slate-700 mb-1">Không thể tải dữ liệu</h4>
                    <p class="text-[11px] text-slate-400 leading-relaxed max-w-[200px] mx-auto mb-2">Phiên đăng nhập có thể đã hết hạn hoặc kết nối bị gián đoạn.</p>
                    <button onclick="window.location.reload()" class="bg-sky-600 hover:bg-sky-700 text-white font-semibold text-[11px] px-3 py-1 rounded-lg transition-colors shadow-xs">
                        <i class="fa-solid fa-rotate mr-1"></i> Tải lại trang
                    </button>
                `;
                empty.classList.remove('hidden');
            });
    }

    // "Hiển thị 1 - 50 trên tổng số 55  ◀ Trang 1 / 2 ▶", shown even when there is a single page.
    function renderPipelineFooter(data) {
        const from = data.total === 0 ? 0 : (data.page - 1) * data.per_page + 1;
        const to = data.total === 0 ? 0 : from + data.shown - 1;
        const lastPage = Math.max(1, data.last_page);
        document.getElementById('pipeline-count').innerHTML =
            `Hiển thị ${from} - ${to} trên tổng số <strong class="text-slate-800">${data.total}</strong>`;
        document.getElementById('pipeline-page').textContent = `Trang ${data.page} / ${lastPage}`;
        document.getElementById('pipeline-prev').disabled = data.page <= 1;
        document.getElementById('pipeline-next').disabled = data.page >= lastPage;

        const more = document.getElementById('pipeline-more');
        more.parentElement.classList.toggle('hidden', !data.more_url);
        more.href = data.more_url || '#';
        document.getElementById('pipeline-footer').classList.remove('hidden');
    }

    function goToPipelinePage(step) {
        const target = pipelineState.page + step;
        if (target < 1 || target > pipelineState.lastPage) {
            return;
        }
        pipelineState.page = target;
        loadPipelineRows(false);
    }

    function buildPipelineButton(action) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'text-white text-xs font-semibold px-3 py-1.5 rounded-lg transition-colors shadow-xs ' + (PIPELINE_BUTTONS[action.tone] || PIPELINE_BUTTONS.sky);
        button.innerHTML = `<i class="fa-solid ${escapeHtml(action.icon)} mr-1"></i> ${escapeHtml(action.label)}`;
        button.onclick = () => runPipelineAction(action, button);
        return button;
    }

    // Buttons that apply to the whole tab, such as "Chạy lại tất cả".
    function renderPipelineTabActions(actions) {
        const bar = document.getElementById('pipeline-tab-actions');
        bar.innerHTML = '';
        actions.forEach(action => bar.appendChild(buildPipelineButton(action)));
        bar.classList.toggle('hidden', actions.length === 0);
        bar.classList.toggle('flex', actions.length > 0);
    }

    function buildPipelineCard(item) {
        const card = document.createElement('div');
        card.dataset.key = item.key;
        card.className = 'p-2.5 rounded-lg bg-white border border-slate-200 hover:bg-slate-100 hover:border-sky-400 cursor-pointer transition-all flex items-center justify-between group shadow-xs';
        card.onclick = () => selectPipelineItem(item);
        card.innerHTML = `
            <div class="min-w-0">
                <span class="block truncate text-slate-700 group-hover:text-slate-900 font-semibold text-xs">
                    <span class="font-bold text-slate-900">#${escapeHtml(item.ticket_id)}</span> · ${escapeHtml(item.title)}
                </span>
                <span class="block text-[10px] font-sans text-slate-500 mt-0.5 truncate">${escapeHtml(item.subtitle)}</span>
            </div>
            <span class="ml-2 flex-shrink-0 text-[10px] px-2 py-0.5 rounded-full font-bold border ${PIPELINE_TONES[item.badge.tone] || PIPELINE_TONES.slate}">${escapeHtml(item.badge.label)}</span>
        `;
        return card;
    }

    function selectPipelineItem(item) {
        pipelineState.selectedKey = item.key;
        document.querySelectorAll('#pipeline-list > div').forEach(card => {
            const active = card.dataset.key === item.key;
            card.classList.toggle('bg-sky-50', active);
            card.classList.toggle('border-sky-500', active);
        });

        document.getElementById('pipeline-placeholder').classList.add('hidden');
        const header = document.getElementById('pipeline-detail-header');
        header.classList.remove('hidden');
        header.classList.add('flex');
        document.getElementById('pipeline-detail-title').textContent = '#' + item.ticket_id + ' · ' + item.title;

        const badge = document.getElementById('pipeline-detail-badge');
        badge.textContent = item.badge.label;
        badge.className = 'text-xs px-3 py-1 rounded-full font-bold border ' + (PIPELINE_TONES[item.badge.tone] || PIPELINE_TONES.slate);

        const actions = document.getElementById('pipeline-actions');
        actions.innerHTML = '';
        item.actions.forEach(action => actions.appendChild(buildPipelineButton(action)));

        const detail = document.getElementById('pipeline-detail');
        detail.textContent = item.detail + (item.note ? '\n\n' + item.note : '');
        detail.classList.remove('hidden');
    }

    function showPipelineMessage(ok, text) {
        const box = document.getElementById('pipeline-message');
        box.textContent = text;
        box.className = 'mb-4 rounded-xl border px-4 py-2.5 text-xs font-semibold ' +
            (ok ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-rose-50 border-rose-200 text-rose-800');
    }

    async function runPipelineAction(action, button) {
        if (action.confirm && !window.confirm(action.confirm)) {
            return;
        }
        const fields = action.fields ? { ...action.fields } : null;
        button.disabled = true;
        button.classList.add('opacity-60');
        try {
            const response = await fetch(action.url, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                },
                body: fields ? new URLSearchParams(fields) : undefined,
            });
            const result = await response.json().catch(() => ({ ok: false, message: 'Thao tác thất bại (mã ' + response.status + ').' }));
            showPipelineMessage(result.ok === true, result.message || 'Thao tác thất bại.');
            if (result.ok === true) {
                pipelineState.changed = true;
            }
        } catch (error) {
            showPipelineMessage(false, 'Không gửi được yêu cầu.');
        }
        loadPipelineRows(true);
    }
</script>
