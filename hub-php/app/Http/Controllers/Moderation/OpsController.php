<?php

namespace App\Http\Controllers\Moderation;

use App\Domain\Moderation\Access;
use App\Domain\Moderation\Meters;
use App\Domain\Moderation\Orphans;
use App\Domain\Moderation\Promotion;
use App\Domain\Usage\Usage;
use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * `/ops`, the stats page (issue #113). Behind `Access::moderatorCaller()`
 * because no other capability fits. The numbers count pictures in every
 * moderation state.
 */
class OpsController extends ModerationController
{
    public function show(): View|RedirectResponse
    {
        if (Access::moderatorCaller() === null) {
            return Access::refuse('/ops');
        }
        $now = new DateTimeImmutable;
        $report = Meters::fetch($now);
        $unclaimed = Orphans::unclaimed(Orphans::CLEANUP_BATCH);

        return view('moderation.ops', [
            'report' => $report,
            'promotion' => Promotion::status($now),
            'stuckDeletions' => count(Orphans::abandonedDeletions($now)),
            'swept' => ['objects' => count($unclaimed), 'bytes' => array_sum(array_column($unclaimed, 'bytes')), 'since' => $unclaimed[0]['created_at'] ?? null],
            'usage' => [
                'weekUsers' => Usage::users('week', 26),
                'dayUsers' => Usage::users('day', 30),
                'weekDownloads' => Usage::downloads('week', 26),
                'dayDownloads' => Usage::downloads('day', 30),
            ],
            'measured' => array_values(array_filter($report['meters'], fn ($m) => $m['basis'] !== 'dashboard')),
            'dashboard' => array_values(array_filter($report['meters'], fn ($m) => $m['basis'] === 'dashboard')),
        ]);
    }
}
