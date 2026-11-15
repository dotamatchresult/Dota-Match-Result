<?php

namespace App\Services\DailyChallenge;

use App\Models\ChallengeNotification;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Tells whether the challenge day a match belongs to has already been reviewed.
 *
 * The end-of-day review (challenges:review-daily) runs at dota.daily_challenge.review_time
 * in the challenge timezone. A match that finished before the most recent review that
 * actually ran belongs to a reviewed (closed) day. A review that was deferred by
 * ChallengeReviewGuardService (pending review_delayed notification created that day)
 * has not run yet, so that day is still open.
 *
 * Used by matches:backfill so backfilled matches are only scored for open days (Q4).
 */
class ChallengeDayReviewState
{
    public function isReviewed(CarbonInterface $finishedAt): bool
    {
        return Carbon::instance($finishedAt)->lt($this->lastCompletedReviewAt());
    }

    public function lastCompletedReviewAt(): Carbon
    {
        $timezone = config('dota.daily_challenge.timezone', 'Asia/Jakarta');
        $reviewTime = (string) config('dota.daily_challenge.review_time', '23:00');

        $now = now($timezone);
        $todayReview = $now->copy()->setTimeFromTimeString($reviewTime);
        $lastReview = $now->gte($todayReview) ? $todayReview : $todayReview->copy()->subDay();

        $deferred = ChallengeNotification::query()
            ->where('type', 'review_delayed')
            ->where('status', 'pending')
            ->whereDate('created_at', $lastReview->toDateString())
            ->exists();

        if ($deferred) {
            $lastReview = $lastReview->copy()->subDay();
        }

        return $lastReview;
    }
}
