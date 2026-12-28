<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\NotificationInbox;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    public function index(Request $request, NotificationInbox $inbox): Response
    {
        $user = $request->user();
        $type = (string) $request->string('type', 'all');
        $status = (string) $request->string('status', 'all');

        return Inertia::render('Notifications/Index', [
            'inbox' => function () use ($user, $type, $status, $inbox) {
                $query = $user->notifications()->orderByDesc('id');
                if ($type === 'deadlines') {
                    $query->whereIn('data->type', ['due_soon', 'overdue']);
                } elseif ($type !== 'all') {
                    $query->where('data->type', $type);
                }

                if ($status === 'unread') {
                    $query->whereNull('read_at');
                } elseif ($status === 'read') {
                    $query->whereNotNull('read_at');
                }

                $page = $query->paginate(20)->withQueryString();
                if ($page->isEmpty() && $page->currentPage() > $page->lastPage()) {
                    $page = $query->paginate(20, ['*'], 'page', $page->lastPage())->withQueryString();
                }

                return $page->setCollection($inbox->present($page->getCollection(), details: true));
            },
            'filters' => compact('type', 'status'),
            'deadlines' => fn () => $inbox->upcoming($user),
            'reminderDays' => $user->reminder_days ?? 1,
            'serverTime' => now()->toISOString(),
        ]);
    }

    public function reminders(Request $request): RedirectResponse
    {
        $data = $request->validate(['days' => ['required', 'integer', 'between:1,3']]);
        $request->user()->reminder_days = (int) $data['days'];
        $request->user()->save();

        return back()->with('success', 'Reminder timing saved.');
    }

    public function markAsRead(Request $request, string $id): RedirectResponse
    {
        $request->user()->notifications()->findOrFail($id)->markAsRead();

        return back();
    }

    public function markAsUnread(Request $request, string $id): RedirectResponse
    {
        $request->user()->notifications()->findOrFail($id)->markAsUnread();

        return back();
    }

    public function markAllAsRead(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return back();
    }

    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:20'],
            'ids.*' => ['uuid', 'distinct'],
            'action' => ['required', 'in:read,delete'],
        ]);
        $selected = $request->user()->notifications()->whereIn('id', $data['ids']);
        if ($data['action'] === 'delete') {
            $selected->delete();
        } else {
            $selected->whereNull('read_at')->update(['read_at' => now()]);
        }

        return back();
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $request->user()->notifications()->findOrFail($id)->delete();

        return back();
    }
}
