<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\SystemLogCleaner;
use App\Services\AdminAuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class SystemLogCleanupController extends Controller
{
    public function __construct(
        private readonly SystemLogCleaner $cleaner,
        private readonly AdminAuditService $audit,
    ) {}

    public function deleteFile(Request $request): RedirectResponse
    {
        $name = (string) $request->validate(['file' => ['required', 'string', 'max:255']])['file'];

        try {
            $result = $this->cleaner->deleteFile($name);
        } catch (InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return $this->finish($request, $result, "Đã xoá file log {$name}.");
    }

    public function purgeOlderThan(Request $request): RedirectResponse
    {
        $days = (int) $request->validate(['days' => ['required', 'integer']])['days'];

        try {
            $result = $this->cleaner->deleteOlderThan($days);
        } catch (InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        if ($result['deleted'] === []) {
            return back()->with('success', "Không có file log nào cũ hơn {$days} ngày.");
        }

        return $this->finish($request, $result, 'Đã xoá '.count($result['deleted'])." file log cũ hơn {$days} ngày.");
    }

    /** @param array{deleted: list<string>, bytes: int} $result */
    private function finish(Request $request, array $result, string $message): RedirectResponse
    {
        if ($result['deleted'] !== []) {
            $this->audit->record(
                $request,
                'system_log.delete',
                'system_log',
                null,
                null,
                ['files' => $result['deleted'], 'bytes' => $result['bytes']]
            );
        }

        $freed = number_format($result['bytes'] / 1024, 1);

        return back()->with('success', "{$message} Giải phóng {$freed} KB.");
    }
}
