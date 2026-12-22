<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\ClassProgram;
use App\Models\Listing;
use App\Models\User;
use App\Support\BusinessSupport;
use Carbon\Carbon;
use Illuminate\Http\Request;

class AuditLogService
{
    public function __construct(protected AuditLog $auditLogModel) {}

    public function logActivity(string $action, string $resource, string $resourceId, string $details, ?User $user = null)
    {
        $ipAddress = request()->ip();
        $device    = $this->getDeviceFromUserAgent(request()->userAgent());

        $log = $this->auditLogModel::create([
            'timestamp'   => now(),
            'actor_id'    => $user?->id,
            'actor_email' => $user?->email,
            'action'      => $action,
            'resource'    => $resource,
            'resource_id' => $resourceId,
            'details'     => $details,
            'ip_address'  => $ipAddress,
            'device'      => $device,
        ]);

        return $log;
    }

    /** Record the saved row once, with the authenticated actor and database ID. */
    public function recordListingSave(Listing|ClassProgram $item, bool $created, bool $submitted): void
    {
        $resource = $item instanceof Listing ? 'listing' : 'program';
        $action = $created ? 'Created' : 'Updated';
        $details = "$action $resource #{$item->id}";
        if ($submitted) {
            $action = 'submitted';
            $verb = $created ? 'Submitted' : 'Resubmitted';
            $details = "$verb $resource #{$item->id} for marketplace review";
        }

        try {
            $actor = BusinessSupport::session() ? User::find(BusinessSupport::actorId()) : auth()->user();
            $this->logActivity($action, $resource, (string) $item->id, $details, $actor);
        } catch (\Exception $e) {
            // Keep the same best-effort behaviour as sendSuccess.
            report($e);
        }
    }

    /** Record a dashboard edit using persisted fields. Never include customer details or note text. */
    public function recordBookingEdit(Booking $booking, array $before): void
    {
        $after = $booking->getRawOriginal();
        $changes = [];
        foreach (['date', 'start_time', 'end_time', 'venue_id', 'listing_id', 'user_id', 'status',
                  'payment_method', 'total_price', 'notes', 'players'] as $key) {
            if (!array_key_exists($key, $before)) {
                continue;
            }
            $from = (string) ($before[$key] ?? '');
            $to = (string) ($after[$key] ?? '');
            if ($key === 'start_time' || $key === 'end_time') {
                $from = substr($from, 0, 5);
                $to = substr($to, 0, 5);
            }
            if ($from === $to || ($key === 'total_price' && (float) $from === (float) $to)) {
                continue;
            }
            $field = match ($key) {
                'venue_id' => 'venue', 'listing_id' => 'listing', 'user_id' => 'customer',
                'total_price' => 'total', default => str_replace('_', ' ', $key),
            };
            $changes[] = in_array($key, ['date', 'start_time', 'end_time', 'status', 'payment_method', 'total_price'], true)
                ? "$field from $from to $to" : "$field changed";
        }
        if (!$changes) {
            return;
        }
        try {
            $actor = BusinessSupport::session() ? User::find(BusinessSupport::actorId()) : auth()->user();
            $this->logActivity('updated', 'booking', (string) $booking->id,
                'Booking edited in the admin dashboard — '.implode(', ', $changes), $actor);
        } catch (\Exception $e) {
            report($e);
        }
    }

    public function getLogs(Request $request)
    {
        $records_per_page = $request->records_per_page ?? 25;
        $query            = $this->auditLogModel::with(['actor.roles'])->latest('timestamp');

        if ($request->filled('email')) {
            $email = $request->email;
            $query->where(function ($q) use ($email) {
                $q->where('actor_email', 'LIKE', "%{$email}%")
                    ->orWhereHas('actor', function ($aq) use ($email) {
                        $aq->where('email', 'LIKE', "%{$email}%")
                            ->orWhere('name', 'LIKE', "%{$email}%");
                    });
            });
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('details', 'LIKE', "%{$search}%")
                    ->orWhere('action', 'LIKE', "%{$search}%")
                    ->orWhere('resource', 'LIKE', "%{$search}%")
                    ->orWhere('actor_email', 'LIKE', "%{$search}%")
                    ->orWhereHas('actor', function ($aq) use ($search) {
                        $aq->where('email', 'LIKE', "%{$search}%")
                            ->orWhere('name', 'LIKE', "%{$search}%");
                    });
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('timestamp', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('timestamp', '<=', $request->date_to);
        }

        if ($request->filled('action')) {
            $query->where('action', 'like', '%' . $request->action . '%');
        }

        if ($request->filled('resource')) {
            $query->where('resource', $request->resource);
        }

        if ($request->filled('actor_id')) {
            $query->where('actor_id', $request->actor_id);
        }

        $logs = $query->paginate($records_per_page);

        $stats = $this->getStats();

        $filterOptions = [
            'actions'   => $this->auditLogModel::distinct()->orderBy('action')->pluck('action')->filter()->values(),
            'resources' => $this->auditLogModel::distinct()->orderBy('resource')->pluck('resource')->filter()->values(),
        ];

        return sendSuccess('Audit logs retrieved successfully', compact('logs', 'stats', 'filterOptions'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'action'      => 'required|string|max:100',
            'resource'    => 'nullable|string|max:100',
            'resource_id' => 'nullable|string|max:100',
            'details'     => 'nullable|string|max:2000',
        ]);

        $user = $request->user();
        $log  = $this->logActivity(
            $data['action'],
            $data['resource'] ?? 'general',
            (string) ($data['resource_id'] ?? ''),
            (string) ($data['details'] ?? ''),
            $user
        );

        return sendSuccess('Audit log recorded', ['log' => $log], 201);
    }

    public function exportCsv(Request $request)
    {
        $logs = AuditLog::latest()
            ->when($request->filled('date_from'), function ($query) use ($request) {
                $query->whereDate('timestamp', '>=', $request->date_from);
            })
            ->when($request->filled('date_to'), function ($query) use ($request) {
                $query->whereDate('timestamp', '<=', $request->date_to);
            })
            ->when($request->filled('action'), function ($query) use ($request) {
                $query->where('action', 'like', '%' . $request->action . '%');
            })
            ->get();

        $filename = 'audit-logs-' . now()->format('Y-m-d-His') . '.csv';
        $filePath = storage_path("app/public/exports/{$filename}");

        $directory = dirname($filePath);
        if (! file_exists($directory)) {
            mkdir($directory, 0755, true);
        }

        $file = fopen($filePath, 'w');

        fputcsv($file, ['Timestamp', 'Actor', 'Action', 'Resource', 'Resource ID', 'Details', 'IP Address', 'Device']);

        foreach ($logs as $log) {
            fputcsv($file, [
                $log->formatted_timestamp,
                $log->actor_email ?? 'System',
                $log->action,
                $log->resource,
                $log->resource_id,
                $log->details,
                $log->ip_address,
                $log->device,
            ]);
        }

        fclose($file);

        return sendSuccess('CSV exported successfully', [
            'filename'     => $filename,
            'download_url' => url("/storage/exports/{$filename}"),
        ]);
    }

    public function getStats(): array
    {
        $totalLogs    = $this->auditLogModel::count();
        $uniqueActors = $this->auditLogModel::distinct('actor_id')->count('actor_id');
        $todaysLogs   = $this->auditLogModel::whereDate('timestamp', Carbon::today())->count();
        $actionTypes  = $this->auditLogModel::distinct('action')->count('action');

        return [
            'total_logs'    => $totalLogs,
            'todays_logs'   => $todaysLogs,
            'action_types'  => $actionTypes,
            'unique_actors' => $uniqueActors,
        ];
    }

    private function getDeviceFromUserAgent(?string $userAgent)
    {
        if (! $userAgent) {
            return 'Unknown';
        }

        if (stripos($userAgent, 'Windows') !== false) {
            return 'Windows';
        } elseif (stripos($userAgent, 'Mac') !== false) {
            return 'Mac';
        } elseif (stripos($userAgent, 'iPhone') !== false) {
            return 'iPhone';
        } elseif (stripos($userAgent, 'Android') !== false) {
            return 'Android';
        } elseif (stripos($userAgent, 'iPad') !== false) {
            return 'iPad';
        }
        return 'Unknown';
    }
}
