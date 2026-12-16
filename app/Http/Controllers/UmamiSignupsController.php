<?php

namespace App\Http\Controllers;

use App\Auth\AdminEmails;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Reports sign-ups to Umami, which shows them next to this site's traffic.
 *
 * GET ?start_at=<ISO 8601>&end_at=<ISO 8601>&bucket=hour|day
 * with Authorization: Bearer <UMAMI_SIGNUPS_TOKEN>.
 *
 * Answers with counts only, never who signed up:
 * { "version": 1, "total": 1520, "signups": [{ "t": "2026-12-01T14:00:00Z", "n": 3 }] }
 *
 * What counts as a sign-up: every account in the users table (App\Models\User,
 * created_at), except the admins named in ADMIN_EMAILS, who run the install
 * rather than use it. Accounts are deleted outright, so a deleted account is
 * no longer counted.
 *
 * Added by the umami-signups-endpoint skill; the contract is in its references/contract.md.
 */
class UmamiSignupsController extends Controller
{
    /** About ten years: enough for "all time", small enough to stop a runaway query. */
    private const MAX_DAYS = 3660;

    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('services.umami_signups.token');

        if ($token === '' || ! hash_equals($token, (string) $request->bearerToken())) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $validated = $request->validate([
            'start_at' => ['required', 'date'],
            'end_at' => ['required', 'date', 'after:start_at'],
            'bucket' => ['nullable', 'in:hour,day'],
        ]);

        // Timestamps are stored in the app's timezone, so compare in it and report in UTC.
        $appTimezone = config('app.timezone') ?: 'UTC';
        $start = Carbon::parse($validated['start_at'])->setTimezone($appTimezone);
        $end = Carbon::parse($validated['end_at'])->setTimezone($appTimezone);

        if ($start->diffInDays($end, true) > self::MAX_DAYS) {
            return response()->json(['message' => 'The range is too long.'], 422);
        }

        $format = ($validated['bucket'] ?? 'hour') === 'day' ? 'Y-m-d\T00:00:00\Z' : 'Y-m-d\TH:00:00\Z';

        /** @var class-string<Model> $modelClass */
        $modelClass = config('services.umami_signups.model') ?: User::class;
        $model = new $modelClass;
        $column = $model->getCreatedAtColumn();

        // Global scopes still apply, so soft-deleted users are not counted.
        $users = $modelClass::query();

        // Admins run Creeper rather than sign up for it.
        $admins = app(AdminEmails::class)->all();

        if ($admins !== []) {
            $users->whereNotIn('email', $admins);
        }

        $total = (clone $users)->where($column, '<=', $end)->count();

        $buckets = [];

        (clone $users)
            ->whereBetween($column, [$start, $end])
            ->toBase()
            ->orderBy($column)
            ->select($column)
            ->cursor()
            ->each(function ($row) use (&$buckets, $column, $format, $appTimezone) {
                $key = Carbon::parse($row->{$column}, $appTimezone)->utc()->format($format);
                $buckets[$key] = ($buckets[$key] ?? 0) + 1;
            });

        $signups = [];

        foreach ($buckets as $t => $n) {
            $signups[] = ['t' => $t, 'n' => $n];
        }

        return response()->json([
            'version' => 1,
            'total' => $total,
            'signups' => $signups,
        ]);
    }
}
