<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Issues birthday vouchers. For each club with a configured birthday voucher,
 * the sweep clones that template into a personal, single-use voucher for every
 * eligible member whose birthday falls in the processed window, then notifies
 * the member. Partners configure this on the club form (clubs.meta).
 *
 * Design Tenets:
 * - **Trigger-agnostic**: an idempotent, window-based sweep that is safe to run
 *   from the scheduler, the web-traffic fallback, or a manual Health Center
 *   action - any number of times. It never depends on a queue worker.
 * - **Partner isolation**: only members who joined one of the club's programs
 *   AND have interacted with the partner are eligible, so targeted vouchers
 *   never expose members the partner cannot already see.
 * - **Self-hosted resilience**: a two-day club-local window absorbs missed
 *   runs (downtime, DST, no cron); idempotency lives in the database, not in
 *   cache, so duplicate triggers are harmless.
 */

namespace App\Services;

use App\Models\Club;
use App\Models\Member;
use App\Models\Partner;
use App\Models\Voucher;
use App\Notifications\Member\BirthdayVoucherNotification;
use App\Support\SchedulerFallback;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;

class BirthdayRewardService
{
    /**
     * Days before "today" (club-local) that are still processed. Combined with
     * database idempotency this makes missed or repeated runs harmless.
     */
    public const LOOKBACK_DAYS = 1;

    /**
     * Cache key holding the last sweep summary. Read by the Health Center
     * panel and by the web-traffic fallback gate.
     */
    public const LAST_SWEEP_CACHE_KEY = 'birthday:last_sweep';

    public function __construct(
        protected VoucherService $voucherService,
        protected EntitlementService $entitlementService,
        protected ActivityLogService $activityLogService,
    ) {}

    /**
     * Run the birthday sweep for every enabled club.
     *
     * @return array{clubs: int, skipped_clubs: int, issued: int}
     */
    public function runDue(): array
    {
        $totals = ['clubs' => 0, 'skipped_clubs' => 0, 'issued' => 0];

        Log::info('Birthday reward sweep started');

        Club::query()
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereNotNull('meta->birthday_voucher_id')
            ->where('meta->birthday_voucher_id', '<>', '')
            ->with('partner')
            ->cursor()
            ->each(function (Club $club) use (&$totals): void {
                try {
                    $issued = $this->processClub($club);

                    if ($issued === null) {
                        $totals['skipped_clubs']++;
                    } else {
                        $totals['clubs']++;
                        $totals['issued'] += $issued;
                    }
                } catch (\Throwable $e) {
                    $totals['skipped_clubs']++;
                    Log::error('Birthday reward sweep failed for club', [
                        'club_id' => $club->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });

        cache()->put(self::LAST_SWEEP_CACHE_KEY, [
            'date' => now()->toDateString(),
            'finished_at' => now()->toIso8601String(),
            'issued' => $totals['issued'],
            'skipped_clubs' => $totals['skipped_clubs'],
        ], now()->addHours(48));

        Log::info('Birthday reward sweep completed', $totals);

        return $totals;
    }

    /**
     * Web-traffic fallback for installs without cron. Runs the sweep at most
     * once per day, and only while the scheduler heartbeat is absent — when
     * cron works, the scheduled run owns the sweep and this stays silent.
     *
     * Called from TriggerScheduledFallbacks middleware after the response is
     * sent, so it never adds latency to the request.
     *
     * @return array{clubs: int, skipped_clubs: int, issued: int}|null Null when nothing ran.
     */
    public function maybeRunFallback(): ?array
    {
        return SchedulerFallback::attempt(
            lastRunKey: self::LAST_SWEEP_CACHE_KEY,
            lockKey: 'birthday:sweep-lock',
            task: fn (): array => $this->runDue(),
        );
    }

    /**
     * Process one club. Returns the number of vouchers issued, or null when
     * the club is skipped (missing entitlement or unusable template).
     */
    protected function processClub(Club $club): ?int
    {
        $partner = $club->partner;

        if (! $partner instanceof Partner) {
            Log::notice('Birthday reward skipped: club has no partner', ['club_id' => $club->id]);

            return null;
        }

        if (! $this->entitlementService->can($partner, 'vouchers')) {
            Log::notice('Birthday reward skipped: vouchers feature not available', ['club_id' => $club->id]);

            return null;
        }

        $templateId = (string) ($club->meta['birthday_voucher_id'] ?? '');

        $template = Voucher::query()
            ->whereNull('deleted_at')
            ->where('club_id', $club->id)
            ->where('is_active', true)
            ->find($templateId);

        if (! $template) {
            Log::warning('Birthday reward skipped: template voucher unavailable', [
                'club_id' => $club->id,
                'voucher_id' => $templateId,
            ]);

            return null;
        }

        $validityDays = min(90, max(1, (int) ($club->meta['birthday_voucher_validity_days'] ?? 14)));
        $timezone = $club->time_zone ?: config('app.timezone');
        $today = Carbon::now($timezone)->startOfDay();

        $issued = 0;

        for ($offset = 0; $offset <= self::LOOKBACK_DAYS; $offset++) {
            $occurrence = $today->copy()->subDays($offset);

            foreach ($this->eligibleMembers($club, $partner, $occurrence) as $member) {
                if ($this->issueForMember($club, $template, $member, $occurrence, $validityDays)) {
                    $issued++;
                }
            }
        }

        return $issued;
    }

    /**
     * Members whose birthday falls on the given club-local date and who may
     * receive the club's birthday voucher.
     *
     * @return LazyCollection<int, Member>
     */
    protected function eligibleMembers(Club $club, Partner $partner, Carbon $occurrence): LazyCollection
    {
        $pairs = [[(int) $occurrence->month, (int) $occurrence->day]];

        // In non-leap years, Feb 29 birthdays are celebrated on Feb 28.
        if ($occurrence->month === 2 && $occurrence->day === 28 && ! $occurrence->isLeapYear()) {
            $pairs[] = [2, 29];
        }

        return Member::query()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->whereNotNull('email') // registered members only
            ->whereNotNull('birthday')
            ->where(function ($query) use ($pairs): void {
                foreach ($pairs as [$month, $day]) {
                    $query->orWhere(function ($q) use ($month, $day): void {
                        $q->whereMonth('birthday', $month)->whereDay('birthday', $day);
                    });
                }
            })
            // Joined at least one of the club's programs.
            ->where(function ($query) use ($club): void {
                $query->whereHas('cards', fn ($q) => $q->where('club_id', $club->id))
                    ->orWhereHas('stampCards', fn ($q) => $q->where('club_id', $club->id));
            })
            // Visible to the partner: at least one interaction, ever. Mirrors
            // the partner member list filter (Partner/MemberDataDefinition)
            // without its activity window, so a targeted voucher never exposes
            // a member the partner cannot already see.
            ->where(function ($query) use ($partner): void {
                $query->whereHas('transactions', fn ($q) => $q->whereHas('staff', fn ($s) => $s->where('created_by', $partner->id)))
                    ->orWhereHas('stampTransactions', fn ($q) => $q->whereHas('stampCard', fn ($s) => $s->where('created_by', $partner->id)))
                    ->orWhereHas('voucherRedemptions', fn ($q) => $q->whereHas('voucher.club', fn ($s) => $s->where('created_by', $partner->id)));
            })
            ->cursor();
    }

    /**
     * Clone the template into a personal voucher for one member, unless this
     * birthday occurrence was already handled. Returns true when issued.
     */
    protected function issueForMember(Club $club, Voucher $template, Member $member, Carbon $occurrence, int $validityDays): bool
    {
        $occurrenceDate = $occurrence->toDateString();

        $alreadyIssued = Voucher::query()
            ->where('club_id', $club->id)
            ->where('target_member_id', $member->id)
            ->where('source', 'birthday')
            ->where('meta->birthday->date', $occurrenceDate)
            ->exists();

        if ($alreadyIssued) {
            return false;
        }

        try {
            $voucher = DB::transaction(function () use ($club, $template, $member, $occurrence, $occurrenceDate, $validityDays): Voucher {
                $clone = $template->replicate(['unique_identifier']);

                $clone->code = $this->voucherService->generateUniqueCode($club->id, 8, 'BDAY');
                $clone->is_public = false;
                $clone->is_visible_by_default = false;
                $clone->target_member_id = $member->id;
                $clone->is_single_use = true;
                $clone->max_uses_total = 1;
                $clone->max_uses_per_member = 1;
                $clone->times_used = 0;
                $clone->total_discount_given = 0;
                $clone->unique_members_used = 0;
                $clone->views = 0;
                $clone->last_view = null;
                $clone->claimed_via = 'email';
                $clone->source = 'birthday';
                $clone->source_id = $template->id;
                // Validity counts from (and includes) the birthday, club-local.
                $clone->valid_from = $occurrence->copy()->startOfDay()->setTimezone(config('app.timezone'));
                $clone->valid_until = $occurrence->copy()->addDays($validityDays - 1)->endOfDay()->setTimezone(config('app.timezone'));
                // Merge (not replace) so template flags like google_wallet_enabled
                // keep working on the clone via the existing observers.
                $clone->meta = array_merge($template->meta ?? [], [
                    'birthday' => [
                        'source_voucher_id' => $template->id,
                        'date' => $occurrenceDate,
                        'year' => $occurrence->year,
                    ],
                ]);
                $clone->updated_by = null;
                $clone->save();

                foreach (['background', 'logo'] as $collection) {
                    $media = $template->getFirstMedia($collection);
                    if ($media) {
                        $media->copy($clone, $collection);
                    }
                }

                return $clone;
            });
        } catch (\Throwable $e) {
            Log::error('Birthday voucher issuance failed', [
                'club_id' => $club->id,
                'member_id' => $member->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        $this->activityLogService->log(
            description: 'Birthday voucher issued',
            subject: $voucher,
            event: 'birthday_voucher_issued',
            properties: [
                'club_id' => $club->id,
                'member_id' => $member->id,
                'source_voucher_id' => $template->id,
                'occurrence_date' => $occurrenceDate,
            ],
            logName: 'vouchers',
        );

        $member->notify(new BirthdayVoucherNotification($voucher));

        return true;
    }
}
