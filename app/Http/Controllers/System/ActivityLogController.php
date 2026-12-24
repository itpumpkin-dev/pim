<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ActivityLogController extends Controller
{
    private const EVENTS = ['created', 'updated', 'deleted', 'login', 'logout'];

    public function index(Request $request): Response
    {
        $event = $request->query('event') ?: null;
        $userId = $request->query('user_id') ? (int) $request->query('user_id') : null;
        $dateFrom = $request->query('date_from') ?: null;
        $dateTo = $request->query('date_to') ?: null;

        // the column header filters and sort (TableQuery); "System" = no user, as the rows show it
        $table = TableQuery::make($request, [
            'id' => TableColumn::text('audit_logs.id'),
            'user' => TableColumn::text(DB::raw("coalesce((select nullif(trim(concat_ws(' ', u.first_name, u.last_name)), '') from users u where u.id = audit_logs.user_id), 'System')")),
            'event' => TableColumn::option('audit_logs.event'),
            'auditable_type' => TableColumn::text('audit_logs.auditable_type'),
            'auditable_id' => TableColumn::text('audit_logs.auditable_id'),
            'created_at' => TableColumn::date('audit_logs.created_at'),
        ]);

        $query = AuditLog::with('user');
        $table->apply($query, fn ($q) => $q->orderBy('id', 'desc'));

        if ($event) {
            $query->where('event', $event);
        }
        if ($userId) {
            $query->where('user_id', $userId);
        }
        if ($dateFrom) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        $paginated = $query->paginate(20)->withQueryString();
        $paginated->getCollection()->transform(fn (AuditLog $log) => [
            'id' => $log->id,
            'event' => $log->event,
            'user' => $log->user ? $log->user->name : 'System',
            'auditable_type' => $log->auditable_type ? basename(str_replace('\\', '/', $log->auditable_type)) : null,
            'auditable_id' => $log->auditable_id,
            'created_at' => $log->created_at->toIso8601String(),
        ]);

        return Inertia::render('system/activityLog/index', [
            'activities' => $paginated,
            'events' => self::EVENTS,
            'users' => User::orderBy('first_name')->get()->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name]),
            'filters' => [
                ...$table->props(),
                'event' => $event,
                'user_id' => $userId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);
    }
}
