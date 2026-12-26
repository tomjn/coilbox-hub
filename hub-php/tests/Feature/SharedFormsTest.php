<?php

namespace Tests\Feature;

use App\Domain\Moderation\Reports;
use App\Domain\Replays\LobbyServerOwnership;
use App\Domain\Replays\LobbyServers;
use App\Domain\Skins\SkinOwnership;
use App\Domain\Widgets\WidgetOwnership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/** The report and ownership forms, which several kinds of page share. */
class SharedFormsTest extends ModerationTestCase
{
    use ChecksReplays;

    private const VISITOR = 'aaaaaaaa-0000-4000-8000-00000000000a';

    private const SKIN = 'dddddddd-0000-4000-8000-000000000001';

    private const WIDGET = 'bbbbbbbb-2222-4000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->replayMirror();
        Queue::fake();
        $this->uploaded(self::BAR, 'bar-tangerine', self::summary('bar-tangerine'), 'Charlson');
        $this->check(self::BAR);
        $now = '2026-12-01 10:00:00.000000';
        DB::table('profile')->insert(['user_id' => self::VISITOR, 'display_name' => 'Visitor', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('skin')->insert([
            'id' => self::SKIN, 'source_repo' => 'Someone/Core-Prime', 'source_key' => hash('sha256', 'someone/core-prime'),
            'title' => 'Core Prime', 'author' => 'someone', 'licence' => 'MIT', 'state' => 'listed', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('widget')->insert([
            'id' => self::WIDGET, 'source_url' => 'https://example.com/a.lua', 'source_key' => hash('sha256', 'https://example.com/a.lua'),
            'title' => 'Unit stats', 'author' => 'Someone', 'state' => 'listed', 'sha256' => str_repeat('ab', 32), 'size' => 100,
            'fetched_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->assertSame([], LobbyServers::add(['label' => 'BAR', 'host' => 'server4.beyondallreason.info', 'port' => 8200], self::MODERATOR)['errors']);
        $this->assertNull(LobbyServers::setSlug((int) DB::table('lobby_server')->value('id'), 'bar'));
    }

    public function test_each_report_form_keeps_its_address_ids_and_refusal(): void
    {
        foreach (['replay' => '/replays/'.self::BAR, 'skin' => '/skin/'.self::SKIN] as $kind => $path) {
            $this->signedInAs(self::VISITOR)->post($path.'/report', ['reason' => ' '])->assertRedirect($path.'#'.$kind.'-report');

            $this->get($path)->assertOk()
                ->assertSee('<div id="'.$kind.'-report"', false)
                ->assertSee('action="'.$path.'/report"', false)
                ->assertSee('for="'.$kind.'-report-reason"', false)
                ->assertSee('<p id="'.$kind.'-report-hint"', false)
                ->assertSee('<textarea id="'.$kind.'-report-reason" name="reason" rows="3" required maxlength="'.Reports::MAX_REASON.'" aria-describedby="'.$kind.'-report-hint"', false)
                ->assertSee('<p role="alert" class="text-sm text-red-400">Say what is wrong, in a sentence or two.</p>', false);
        }
    }

    public function test_each_ownership_form_keeps_its_address_ids_and_refusal(): void
    {
        $kinds = [
            'widget' => ['/widget/'.self::WIDGET, WidgetOwnership::class],
            'skin' => ['/skin/'.self::SKIN, SkinOwnership::class],
            'server' => ['/servers/bar', LobbyServerOwnership::class],
        ];
        foreach ($kinds as $kind => [$path, $class]) {
            $this->signedInAs(self::VISITOR)->withSession([$kind.'Ownership' => 'notSent'])->get($path)->assertOk()
                ->assertSee('action="'.$path.'/ownership"', false)
                ->assertSee('for="'.$kind.'-ownership-note"', false)
                ->assertSee('<textarea id="'.$kind.'-ownership-note" name="note" rows="4" maxlength="'.$class::MAX_NOTE.'"', false)
                ->assertSee('<p role="alert" class="text-sm text-red-400">'.e($class::MESSAGES['notSent']).'</p>', false);
        }
    }
}
