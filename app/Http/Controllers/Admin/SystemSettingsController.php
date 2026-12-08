<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminAuditService;
use App\Services\Settings\RuntimeSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class SystemSettingsController extends Controller
{
    public function __construct(
        private readonly RuntimeSettingsService $settings,
        private readonly AdminAuditService $audit,
    ) {}

    public function index(): View
    {
        $groups = [];
        foreach ($this->settings->rows() as $row) {
            $groups[$row['group']][] = $row;
        }

        return view('admin.settings', ['groups' => $groups]);
    }

    public function update(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'settings' => ['required', 'array'],
        ])['settings'];

        try {
            $changes = $this->settings->save($input, (string) $request->session()->get('admin_username', 'unknown'));
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        if ($changes === []) {
            return back()->with('success', 'Không có cấu hình nào thay đổi.');
        }

        $this->audit->record(
            $request,
            'settings.update',
            'system_settings',
            null,
            array_map(static fn (array $change) => $change['old'], $changes),
            array_map(static fn (array $change) => $change['new'], $changes)
        );

        return back()->with('success', 'Đã lưu '.count($changes).' cấu hình. Hệ thống áp dụng trong vòng 15 giây, không cần khởi động lại.');
    }

    public function reset(Request $request): RedirectResponse
    {
        $key = (string) $request->validate(['key' => ['required', 'string', 'max:100']])['key'];

        try {
            $deleted = $this->settings->reset($key, (string) $request->session()->get('admin_username', 'unknown'));
        } catch (InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        if ($deleted) {
            $this->audit->record($request, 'settings.reset', 'system_settings', null, null, ['key' => $key]);
        }

        return back()->with('success', 'Đã khôi phục giá trị mặc định (.env) cho cấu hình này.');
    }
}
