<?php

namespace Tests\Unit\Gallery;

use App\Domain\Container\Json;
use App\Domain\Gallery\Workshop\BarPack;
use App\Domain\Gallery\Workshop\Compile;
use App\Domain\Gallery\Workshop\LobbyCommands;
use App\Domain\Gallery\Workshop\Lua;
use App\Domain\Gallery\Workshop\LuaSyntax;
use App\Domain\Gallery\Workshop\PatchTree;
use App\Domain\Gallery\Workshop\PresetCommands;
use App\Domain\Gallery\Workshop\Project;
use App\Domain\Gallery\Workshop\Room;
use App\Domain\Gallery\Workshop\TooLarge;
use App\Support\RequestTiming;
use Illuminate\Support\Facades\Blade;
use stdClass;
use Tests\TestCase;

/**
 * Ported from `lib/workshop/lobbyCommands.test.ts`, `presetCommands.test.ts` and
 * `barPack.test.ts`. The deep nesting case from lobbyCommands.test.ts has no
 * equivalent: `Json::decode()` refuses a payload nested past 512 levels, so one
 * never reaches these classes.
 */
class WorkshopTest extends TestCase
{
    /** A payload as the item page holds it: objects as `stdClass`, arrays as lists. */
    private function payload(mixed $value): mixed
    {
        return Json::decode(json_encode($value));
    }

    private function lobby(mixed $value): ?array
    {
        return LobbyCommands::commands($this->payload($value));
    }

    private function obj(array $values = []): stdClass
    {
        return (object) $values;
    }

    // lobbyCommands.test.ts

    public function test_the_project_on_issue_418_packs_to_one_tweakdefs_line(): void
    {
        $commands = $this->lobby([
            'name' => 'Disabled AKs in BA',
            'gameName' => 'Balanced Annihilation V15.9.8',
            'edits' => ['text' => $this->obj(), 'menus' => $this->obj(), 'clones' => $this->obj(), 'disabled' => ['corak'], 'overrides' => $this->obj()],
        ]);
        $this->assertCount(1, $commands['lines']);
        $this->assertStringStartsWith('!bset tweakdefs ', $commands['lines'][0]);
        $this->assertSame([], $commands['withheld']);
        $this->assertStringContainsString('["corak"] = true', $commands['chunks'][0]['lua']);
    }

    public function test_a_field_change_and_a_switched_off_unit_share_one_tweakdefs_line(): void
    {
        $commands = $this->lobby(['edits' => ['overrides' => ['armcom' => ['maxDamage' => 1]], 'disabled' => ['corak']]]);
        $this->assertCount(1, $commands['lines']);
        $this->assertSame('tweakdefs', explode(' ', $commands['lines'][0])[1]);
    }

    public function test_a_typed_number_against_the_games_own_unit_notes_it_is_written_as_typed(): void
    {
        $commands = $this->lobby(['edits' => ['overrides' => ['armcom' => ['maxDamage' => 1]], 'disabled' => ['corak']]]);
        $this->assertSame('These lines write each value as typed. The game may load some of them as something else.', $commands['typedValuesNote']);
    }

    public function test_a_switched_off_unit_alone_gets_no_typed_values_note(): void
    {
        $this->assertNull($this->lobby(['edits' => ['disabled' => ['corak']]])['typedValuesNote']);
    }

    public function test_a_text_only_field_change_gets_no_typed_values_note(): void
    {
        $commands = $this->lobby(['edits' => ['overrides' => ['armcom' => ['description' => 'x']], 'disabled' => ['corak']]]);
        $this->assertNull($commands['typedValuesNote']);
    }

    public function test_a_number_against_a_copys_own_field_gets_no_typed_values_note(): void
    {
        $commands = $this->lobby(['edits' => [
            'clones' => ['armhuge' => ['key' => 'armhuge', 'def' => ['maxDamage' => 1]]],
            'overrides' => ['armhuge' => ['maxDamage' => 2]],
            'disabled' => ['corak'],
        ]]);
        $this->assertNull($commands['typedValuesNote']);
    }

    public function test_no_lines_at_all_when_part_of_the_project_would_be_missing_from_them(): void
    {
        $commands = $this->lobby(['edits' => [
            'clones' => ['big' => ['key' => 'armhuge', 'def' => ['description' => str_repeat('x', 13000)]]],
            'disabled' => ['corak'],
        ]]);
        $this->assertSame([], $commands['lines']);
        $this->assertSame(['"1 unit added" is too long for one autohost command.'], $commands['withheld']);
        // The Lua is still there to read.
        $this->assertCount(2, $commands['chunks']);
    }

    public function test_two_copies_claiming_one_name_withhold_the_lines(): void
    {
        $commands = $this->lobby(['edits' => ['clones' => [
            'first' => ['key' => 'armdup', 'def' => ['maxDamage' => 1]],
            'second' => ['key' => 'armdup', 'def' => ['maxDamage' => 2]],
        ]]]);
        $this->assertSame([], $commands['lines']);
        $this->assertSame(['More than one copy in this project is named armdup.'], $commands['withheld']);
    }

    public function test_what_a_lobby_cannot_carry_is_said_beside_the_lines(): void
    {
        $commands = $this->lobby([
            'edits' => ['disabled' => ['corak'], 'text' => ['armcom' => ['en' => ['name' => 'A', 'description' => 'B']]]],
            'readOnlyLua' => [['title' => 't', 'lua' => 'x()', 'note' => 'n']],
        ]);
        $this->assertCount(1, $commands['lines']);
        $this->assertCount(2, $commands['notCarried']);
        $this->assertStringStartsWith('2 name or description edits.', $commands['notCarried'][0]);
    }

    public function test_imported_lua_the_decoder_proved_parses_is_in_the_lines_not_listed_as_missing(): void
    {
        $commands = $this->lobby([
            'edits' => ['disabled' => ['corak']],
            'readOnlyLua' => [['title' => 'tweakdefs', 'lua' => 'do local imported = 1 end', 'note' => 'n', 'form' => 'block']],
        ]);
        $this->assertSame([], $commands['notCarried']);
        $lua = implode("\n", array_column($commands['chunks'], 'lua'));
        $this->assertStringContainsString('local imported = 1', $lua);
        // First, because the import is the baseline the author edited on top of.
        $this->assertSame('tweakdefs', $commands['chunks'][0]['title']);
    }

    public function test_imported_lua_that_never_parsed_is_left_out_and_said_so(): void
    {
        $commands = $this->lobby([
            'edits' => ['disabled' => ['corak']],
            'readOnlyLua' => [['title' => 't', 'lua' => 'not lua {{{', 'note' => 'n', 'form' => 'unrecognised']],
        ]);
        $this->assertSame(['1 block of decoded Lua is left out of the output, because it never parsed as Lua and writing it into a file would break the file. It is still carried on the project to read: t.'], $commands['notCarried']);
        $this->assertStringNotContainsString('not lua', implode("\n", array_column($commands['chunks'], 'lua')));
    }

    /** @param list<string> $imports */
    private function importing(array $imports): array
    {
        return $this->lobby([
            'edits' => ['disabled' => ['armflash']],
            'readOnlyLua' => array_map(fn ($lua, $n) => ['title' => "import{$n}", 'lua' => $lua, 'note' => 'n', 'form' => 'block'], $imports, array_keys($imports)),
        ]);
    }

    public function test_an_import_that_is_not_whole_by_itself_is_left_out_and_named(): void
    {
        $broken = [
            'local x =', 'for _ in pairs({}) do', 'x = [[',
            'end)() end', 'end)() x = 1; (function()',
            'x = '.str_repeat('(', 300).'1'.str_repeat(')', 300),
        ];
        foreach ($broken as $lua) {
            $commands = $this->importing([$lua, 'local whole = 1']);
            $this->assertSame(['import1', '1 unit switched off'], array_column($commands['chunks'], 'title'), $lua);
            $this->assertCount(1, $commands['lines']);
            $this->assertCount(1, $commands['notCarried']);
            $this->assertStringContainsString('left out of the output', $commands['notCarried'][0]);
            $this->assertStringEndsWith(': import0.', $commands['notCarried'][0]);
        }
        $note = $this->importing(['(', ')'])['notCarried'][0];
        $this->assertStringStartsWith('2 blocks of decoded Lua are left out', $note);
        $this->assertStringEndsWith(': import0, import1.', $note);
    }

    public function test_an_import_is_wrapped_so_a_return_or_a_last_comment_ends_only_itself(): void
    {
        foreach (['local x = 1 -- the end', 'if x then return end return ...'] as $lua) {
            $commands = $this->importing([$lua]);
            $this->assertSame([], $commands['notCarried']);
            $this->assertSame("do\n(function(...)\n{$lua}\nend)()\nend", $commands['chunks'][0]['lua']);
            $this->assertTrue(LuaSyntax::isWhole(BarPack::minify($commands['chunks'][0]['lua']).' x = 1'));
        }
    }

    public function test_nothing_is_offered_for_a_payload_that_is_not_a_project_or_holds_no_edit(): void
    {
        $this->assertNull(LobbyCommands::commands(null));
        $this->assertNull($this->lobby(['edits' => $this->obj()]));
        $this->assertNull($this->lobby(['edits' => ['text' => ['armcom' => ['en' => ['name' => 'A']]]]]));
        $this->assertNull($this->lobby(['edits' => ['disabled' => 'corak']]));
    }

    // presetCommands.test.ts

    private function preset(array $over = []): array
    {
        return array_merge([
            'participants' => [],
            'gameName' => 'Beyond All Reason test-1234',
            'mapName' => 'Supreme Isthmus V2',
            'startPosType' => 2,
            'modOptionValues' => $this->obj(),
        ], $over);
    }

    private function ai(array $over = []): array
    {
        return array_merge([
            'id' => 'a',
            'kind' => 'ai',
            'name' => 'Barbarian',
            'ai' => ['shortName' => 'BARb', 'kind' => 'native'],
            'side' => 'Armada',
            'color' => [1, 0, 0],
            'allyTeam' => 1,
            'spectator' => false,
        ], $over);
    }

    private function human(): array
    {
        return ['id' => 'you', 'kind' => 'you', 'name' => 'Tom', 'side' => 'Cortex', 'allyTeam' => 0, 'spectator' => false];
    }

    private function presetFor(array $over = [], array $factions = []): array
    {
        return PresetCommands::commands($this->payload($this->preset($over)), $factions);
    }

    private function startingWith(array $lines, string $prefix): array
    {
        return array_values(array_filter($lines, fn ($line) => str_starts_with($line, $prefix)));
    }

    public function test_the_map_comes_first(): void
    {
        $this->assertSame('!map Supreme Isthmus V2', $this->presetFor()['lines'][0]);
    }

    public function test_the_start_position_type_is_set_before_anything_that_depends_on_it(): void
    {
        $lines = $this->presetFor(['startPosType' => 1])['lines'];
        $this->assertSame(1, array_search('!bSet startPosType 1', $lines, true));
    }

    public function test_a_start_position_type_the_engine_does_not_define_is_left_out(): void
    {
        $this->assertSame([], $this->startingWith($this->presetFor(['startPosType' => 7])['lines'], '!bSet startPosType'));
    }

    public function test_every_changed_mod_option_becomes_its_own_bset_line(): void
    {
        $lines = $this->presetFor(['modOptionValues' => ['maxunits' => '1000', 'deathmode' => 'killall']])['lines'];
        $this->assertContains('!bSet maxunits 1000', $lines);
        $this->assertContains('!bSet deathmode killall', $lines);
    }

    public function test_mod_options_are_sorted_by_name(): void
    {
        $lines = $this->presetFor(['startPosType' => 7, 'modOptionValues' => ['zed' => '1', 'Alpha' => '2', 'beta' => '3']])['lines'];
        $this->assertSame(['!map Supreme Isthmus V2', '!bSet Alpha 2', '!bSet beta 3', '!bSet zed 1'], $lines);
    }

    public function test_start_boxes_carry_the_same_grid_on_spads_one_based_team_number(): void
    {
        $lines = $this->presetFor(['startRects' => $this->obj(['0' => ['left' => 0, 'top' => 0, 'right' => 50, 'bottom' => 200]])])['lines'];
        $this->assertContains('!addBox 0 0 50 200 1', $lines);
    }

    public function test_no_boxes_unless_the_engine_is_told_players_choose_in_game(): void
    {
        $lines = $this->presetFor([
            'startPosType' => 0,
            'startRects' => $this->obj(['0' => ['left' => 0, 'top' => 0, 'right' => 50, 'bottom' => 200]]),
        ])['lines'];
        $this->assertSame([], $this->startingWith($lines, '!addBox'));
    }

    public function test_an_ai_becomes_a_bot_placed_on_its_ally_team_counting_from_one(): void
    {
        $lines = $this->presetFor(['participants' => [$this->ai()]])['lines'];
        $this->assertContains('!addBot Barbarian Armada BARb', $lines);
        $this->assertContains('!force %Barbarian team 2', $lines);
    }

    public function test_balancing_is_turned_off_before_a_force_or_the_host_refuses_it(): void
    {
        $lines = $this->presetFor(['participants' => [$this->ai()]])['lines'];
        $this->assertContains('!set autoBalance off', $lines);
        $this->assertLessThan(array_search('!force %Barbarian team 2', $lines, true), array_search('!set autoBalance off', $lines, true));
    }

    public function test_a_bot_is_added_before_it_is_placed(): void
    {
        $lines = $this->presetFor(['participants' => [$this->ai()]])['lines'];
        $this->assertLessThan(array_search('!force %Barbarian team 2', $lines, true), array_search('!addBot Barbarian Armada BARb', $lines, true));
    }

    public function test_a_bot_name_a_lobby_will_not_take_is_rewritten_and_the_page_says_so(): void
    {
        $commands = $this->presetFor(['participants' => [$this->ai(['name' => 'Bad Guy #1!'])]]);
        $this->assertContains('!addBot BadGuy1 Armada BARb', $commands['lines']);
        $this->assertContains("1 bot was renamed. A lobby only takes letters, digits and brackets in a bot's name.", $commands['notCarried']);
    }

    public function test_two_bots_cannot_share_one_lobby_name(): void
    {
        $lines = $this->presetFor(['participants' => [$this->ai(['id' => 'a', 'name' => 'Bot']), $this->ai(['id' => 'b', 'name' => 'Bot'])]])['lines'];
        $this->assertContains('!addBot Bot Armada BARb', $lines);
        $this->assertContains('!addBot Bot2 Armada BARb', $lines);
    }

    public function test_very_many_bots_of_one_name_are_numbered_in_order(): void
    {
        // Counting from 2 again for each bot would try over a billion names.
        $bots = array_fill(0, 50_000, ['kind' => 'ai', 'name' => 'Bot', 'ai' => ['shortName' => 'BARb']]);
        $lines = $this->startingWith($this->presetFor(['participants' => $bots])['lines'], '!addBot');
        $this->assertSame(['!addBot Bot 0 BARb', '!addBot Bot2 0 BARb', '!addBot Bot3 0 BARb'], array_slice($lines, 0, 3));
        $this->assertSame('!addBot Bot50000 0 BARb', $lines[49_999]);
    }

    public function test_long_names_cut_to_the_same_start_are_numbered_from_one_count(): void
    {
        // Eight names that share their first 19 letters, each used twice, so all of them count through "xxxxxxxxxxxxxxxxxxN".
        $names = array_map(fn (string $last) => str_repeat('x', 19).$last, ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j']);
        $bots = array_merge(...array_map(fn (string $name) => array_fill(0, 2, ['kind' => 'ai', 'name' => $name, 'ai' => ['shortName' => 'BARb']]), $names));
        $added = array_map(fn (string $line) => explode(' ', $line)[1], $this->startingWith($this->presetFor(['participants' => $bots])['lines'], '!addBot'));

        $cut = str_repeat('x', 19);
        $this->assertSame([$cut.'a', $cut.'2', $cut.'b', $cut.'3', $cut.'c', $cut.'4'], array_slice($added, 0, 6));
        // The one digit numbers run out, so the start is cut one shorter.
        $this->assertSame([$cut.'h', $cut.'9', $cut.'i', str_repeat('x', 18).'10', $cut.'j', str_repeat('x', 18).'11'], array_slice($added, 14));
    }

    public function test_a_side_rolled_at_launch_is_asked_for_as_the_games_first_and_said_so(): void
    {
        $commands = $this->presetFor(['participants' => [$this->ai(['side' => '__random__'])]]);
        $this->assertContains('!addBot Barbarian 0 BARb', $commands['lines']);
        $this->assertContains("1 bot had a random faction. A lobby cannot roll one, so it gets the game's first. Set it in the lobby by hand.", $commands['notCarried']);
    }

    public function test_no_lines_at_all_when_a_bot_in_the_roster_cannot_be_named_to_the_host(): void
    {
        $commands = $this->presetFor(['participants' => [$this->ai(), $this->ai(['id' => 'b', 'ai' => ['shortName' => '', 'kind' => 'native']])]]);
        $this->assertSame([], $commands['lines']);
        $this->assertSame(['One of the AI players does not say which AI it is, so the roster would be short a player.'], $commands['withheld']);
    }

    public function test_a_line_break_in_a_preset_never_adds_a_command(): void
    {
        foreach (["\n", "\r", "\u{2028}"] as $break) {
            $this->assertNull($this->presetForOrNull(['mapName' => "Comet{$break}!stop"]));

            $options = $this->presetFor(['modOptionValues' => (object) ['a' => "1{$break}!stop", "b{$break}!stop" => '1', 'c' => '1']]);
            $this->assertSame(['!bSet c 1'], $this->startingWith($options['lines'], '!bSet c'));
            $this->assertStringNotContainsString('!stop', implode(' ', $options['lines']));
            $this->assertContains('2 mod options with a line break in the name or value, which a chat command cannot hold.', $options['notCarried']);

            $bot = $this->presetFor(['participants' => [$this->ai(['ai' => ['shortName' => "BARb{$break}!stop", 'kind' => 'native']])]]);
            $this->assertSame([], $bot['lines']);

            $named = $this->presetFor(['participants' => [$this->ai(['name' => "Bob{$break}!stop", 'side' => "Armada{$break}!stop"])]]);
            $this->assertContains('!addBot Bobstop Armada BARb', $named['lines']);
        }
    }

    public function test_the_spectating_human_is_not_a_bot_and_neither_is_the_one_playing(): void
    {
        $lines = $this->presetFor(['participants' => [$this->human(), $this->ai()]])['lines'];
        $this->assertCount(1, $this->startingWith($lines, '!addBot'));
    }

    public function test_what_a_lobby_cannot_carry_is_named_not_quietly_dropped(): void
    {
        $notCarried = $this->presetFor([
            'participants' => [$this->human(), $this->ai()],
            'restrictions' => ['disabledUnits' => ['corak'], 'advantage' => 0.1],
        ])['notCarried'];
        $this->assertContains('Team colours. A lobby gives every bot the same colour and lets each person pick their own.', $notCarried);
        $this->assertContains("The faction each person plays. Only a bot's can be set from the chat.", $notCarried);
        $this->assertContains('1 disabled unit, which no autohost command can restrict.', $notCarried);
        $this->assertContains("A resource advantage for the first team, which is not the same as a lobby's handicap.", $notCarried);
    }

    public function test_shared_control_is_named_rather_than_guessed_at(): void
    {
        $commands = $this->presetFor(['participants' => [$this->ai(['id' => 'a', 'team' => 3]), $this->ai(['id' => 'b', 'name' => 'Two', 'team' => 3])]]);
        $this->assertContains('Players sharing control of one team. The host assigns those slots itself.', $commands['notCarried']);
        $this->assertSame([], array_values(array_filter($commands['lines'], fn ($line) => str_contains($line, ' id '))));
    }

    public function test_a_faction_of_two_words_is_asked_for_by_its_first(): void
    {
        $commands = $this->presetFor(['participants' => [$this->ai(['side' => 'Legion Core'])]]);
        $this->assertContains('!addBot Barbarian Legion BARb', $commands['lines']);
        $this->assertSame([], array_values(array_filter($commands['notCarried'], fn ($note) => str_contains($note, 'faction'))));
    }

    public function test_the_first_word_is_still_used_when_the_hub_knows_nothing_of_the_games_factions(): void
    {
        $commands = $this->presetFor(['participants' => [$this->ai(['side' => 'Federation of Kala'])]], []);
        $this->assertContains('!addBot Barbarian Federation BARb', $commands['lines']);
    }

    public function test_a_first_word_that_two_of_the_games_factions_share_picks_neither(): void
    {
        $commands = $this->presetFor(
            ['participants' => [$this->ai(['side' => 'Federation of Kala'])]],
            [['name' => 'Federation of Kala'], ['name' => 'Federation of Zog'], ['name' => 'Loz Alliance']],
        );
        $this->assertContains('!addBot Barbarian 0 BARb', $commands['lines']);
        $this->assertContains('1 bot gets the game\'s first faction, because this game has more than one starting "Federation". Set it in the lobby by hand.', $commands['notCarried']);
    }

    public function test_a_first_word_only_one_faction_starts_with_is_sent_as_it_is(): void
    {
        $commands = $this->presetFor(
            ['participants' => [$this->ai(['side' => 'Federation of Kala'])]],
            [['name' => 'Federation of Kala'], ['name' => 'Loz Alliance']],
        );
        $this->assertContains('!addBot Barbarian Federation BARb', $commands['lines']);
    }

    public function test_a_teams_income_multiplier_does_not_carry_either(): void
    {
        $this->assertContains(
            'A resource multiplier for the first team, which a lobby has no setting for.',
            $this->presetFor(['restrictions' => ['incomeMultiplier' => 1.5]])['notCarried'],
        );
    }

    public function test_a_start_box_off_the_grid_is_left_out_rather_than_sent_as_nonsense(): void
    {
        $commands = $this->presetFor(['startRects' => $this->obj([
            '0' => ['left' => 0, 'top' => 0, 'right' => 50, 'bottom' => 200],
            '1' => ['left' => 180, 'top' => 0, 'right' => 90, 'bottom' => 200],
        ])]);
        $this->assertSame(['!addBox 0 0 50 200 1'], $this->startingWith($commands['lines'], '!addBox'));
        $this->assertContains('1 start box the grid does not allow, so that team picks anywhere.', $commands['notCarried']);
    }

    public function test_a_preset_with_nothing_but_a_map_still_gets_the_one_line_worth_pasting(): void
    {
        $commands = $this->presetFor(['startPosType' => 7]);
        $this->assertSame(['!map Supreme Isthmus V2'], $commands['lines']);
        $this->assertSame([], $commands['withheld']);
    }

    public function test_nothing_is_offered_for_a_payload_that_is_not_a_preset(): void
    {
        $this->assertNull(PresetCommands::commands(null));
        $this->assertNull(PresetCommands::commands($this->payload(['participants' => [], 'gameName' => 'x'])));
        $this->assertNull(PresetCommands::commands($this->payload(['edits' => ['disabled' => ['corak']]])));
        $this->assertNull($this->presetForOrNull(['mapName' => '']));
    }

    private function presetForOrNull(array $over): ?array
    {
        return PresetCommands::commands($this->payload($this->preset($over)));
    }

    // barPack.test.ts

    /** @return list<array> */
    private function golden(): array
    {
        return json_decode((string) file_get_contents(resource_path('vendor/bar-pack-golden.json')), true);
    }

    public function test_every_golden_project_packs_to_the_lines_coilbox_does(): void
    {
        $raw = Json::decode((string) file_get_contents(resource_path('vendor/bar-pack-golden.json')));
        $golden = $this->golden();
        $this->assertNotEmpty($golden);
        foreach ($raw as $i => $entry) {
            $project = Project::read($entry->project);
            $this->assertNotNull($project, $entry->name);
            $chunks = Compile::compile($project)['chunks'];
            $this->assertEquals($golden[$i]['chunks'], $chunks, "chunks for {$entry->name}");
            $this->assertEquals($golden[$i]['pack'], BarPack::pack($chunks), "pack for {$entry->name}");
        }
    }

    public function test_the_fixture_covers_a_table_chunk_a_split_and_a_chunk_that_fits_nowhere(): void
    {
        $golden = $this->golden();
        $forms = array_merge(...array_map(fn ($e) => array_column($e['chunks'], 'form'), $golden));
        $this->assertContains('table', $forms);
        $this->assertNotEmpty(array_filter($golden, fn ($e) => count($e['pack']['tweakdefs']) > 1));
        $this->assertNotEmpty(array_filter($golden, fn ($e) => $e['pack']['oversized'] !== []));
    }

    public function test_a_comment_marker_inside_a_string_is_not_a_comment(): void
    {
        $this->assertSame('x = "a -- b" y = 1', BarPack::minify("x = \"a -- b\"  -- gone\ny = 1"));
    }

    public function test_a_comment_ends_at_a_line_break_of_either_kind(): void
    {
        $this->assertSame('if a then end', BarPack::minify("if a then -- c\rend"));
        $this->assertSame('x = 1 y = 2', BarPack::minify("x = 1 -- c\ry = 2"));
        $this->assertSame('x = 1 y = 2', BarPack::minify("x = 1 -- c\r\ny = 2"));
        $lua = $this->importing(["if a then -- c\rend"])['lines'][0];
        $packed = base64_decode(strtr(explode(' ', $lua)[2], '-_', '+/'));
        $this->assertStringStartsWith('do (function(...) if a then end end)() end ', $packed);
        $this->assertTrue(LuaSyntax::isWhole($packed));
    }

    /**
     * At this size the old search took time in proportion to the square of the
     * length, which is far past any test timeout. Nothing here is timed.
     */
    public function test_long_strings_and_comments_are_read_once(): void
    {
        $n = 100_000;
        $equals = str_repeat('=', $n);
        $nearCloses = str_repeat(']', 3 * $n);
        $this->assertSame("x=[{$equals}[{$nearCloses}]{$equals}]", BarPack::minify("x=[{$equals}[{$nearCloses}]{$equals}]"));
        $this->assertSame('y', BarPack::minify("--[{$equals}[{$nearCloses}]{$equals}]y"));
        foreach (['x=[=['.$nearCloses, str_repeat('[=[a', $n), str_repeat('[=', $n)] as $open) {
            $this->assertSame($open, BarPack::minify($open));
        }
    }

    public function test_an_import_too_long_for_a_slot_is_still_checked_and_only_once(): void
    {
        $whole = str_repeat("x = 1\n", 5000);
        foreach ([$whole => true, $whole.'x =' => false] as $lua => $parses) {
            $first = $this->importing([$lua]);
            $this->assertSame($first, $this->importing([$lua]));
            // Whole, so it is missing from the lines and they are withheld. Broken, so the rest is offered without it.
            $this->assertSame($parses ? ['"import0" is too long for one autohost command.'] : [], $first['withheld']);
            $this->assertCount($parses ? 0 : 1, $first['lines']);
            $this->assertCount($parses ? 0 : 1, $first['notCarried']);
        }

        $timing = app(RequestTiming::class);
        $timing->begin();
        $this->importing([$whole]);
        $this->assertStringContainsString('1 hit, 0 misses', $timing->header(0));
    }

    public function test_every_lua_string_form_survives_minifying(): void
    {
        $this->assertSame("do x = 'a -- b' end", BarPack::minify("do x = 'a -- b' end"));
        $this->assertSame("x = 'she said \"hi\"' y = 2", BarPack::minify("x = 'she said \"hi\"' y = 2"));
        $this->assertSame('x = [[ two  spaces ]] y = 3', BarPack::minify('x = [[ two  spaces ]] y = 3'));
        $this->assertSame('x = [==[ ]] inside ]==] y = 4', BarPack::minify('x = [==[ ]] inside ]==] y = 4'));
        $this->assertSame('do x = 1 end', BarPack::minify("do --[[ across\nlines ]] x = 1 end"));
        $this->assertSame('x = a[b[1]]', BarPack::minify('x = a[b[1]]'));
    }

    public function test_a_table_chunks_tweakdefs_payload_keeps_the_url_safe_alphabet(): void
    {
        $project = Project::read($this->payload(['edits' => ['overrides' => ['corak' => ['name' => 'Танк?']]]]));
        $payload = explode(' ', BarPack::pack(Compile::compile($project)['chunks'])['tweakdefs'][0]);
        $payload = end($payload);
        $this->assertStringNotContainsString('/', $payload);
        $this->assertStringNotContainsString('+', $payload);
    }

    public function test_a_project_coilbox_could_not_parse_is_not_read_at_all(): void
    {
        $this->assertNull(Project::read($this->payload(['edits' => ['disabled' => ['corak', 5]]])));
        $this->assertNull(Project::read($this->payload(['edits' => ['menus' => ['armlab' => [['op' => 'swap', 'unit' => 'a']]]]])));
        $this->assertNull(Project::read($this->payload(['edits' => ['clones' => ['a' => ['def' => $this->obj()]]]])));
        $this->assertNull(Project::read($this->payload(['edits' => null])));
        $this->assertNull(Project::read('nope'));
    }

    public function test_an_index_no_slot_could_hold_is_refused_before_it_is_allocated(): void
    {
        $project = Project::read($this->payload(['edits' => [
            'clones' => ['a' => ['key' => 'armbig', 'def' => $this->obj()]],
            'overrides' => ['armbig' => ['weapons.4000000000.name' => 'x']],
        ]]));
        $this->expectException(TooLarge::class);
        Compile::compile($project);
    }

    public function test_a_path_step_named_proto_is_a_key_like_any_other(): void
    {
        $project = Project::read($this->payload(['edits' => [
            'clones' => ['a' => ['key' => 'armsafe', 'def' => $this->obj()]],
            'overrides' => ['armsafe' => ['__proto__.polluted' => 1]],
        ]]));
        $chunks = Compile::compile($project)['chunks'];
        $this->assertStringContainsString('__proto__ = { polluted = 1 }', $chunks[0]['lua']);
    }

    // The sizes below are ones that take far too long when the time grows with
    // the square of the size, so no test has to measure the time. What is left
    // at the end is small, because a project over a lobby's room is refused.

    /** A copy of one unit with this build list, and these edits to it. */
    private function copyOfOne(array $def, array $edits = []): string
    {
        $project = Project::read($this->payload(['edits' => ['clones' => ['a' => ['key' => 'a', 'def' => $def]]] + $edits]));

        return Compile::compile($project)['chunks'][0]['lua'];
    }

    /** @return list<string> */
    private function unitNames(string $prefix, int $count): array
    {
        return array_map(fn ($i) => $prefix.$i, range(1, $count));
    }

    /** @return list<string> The names in the order the list was written */
    private function buildList(string $lua): array
    {
        preg_match_all('/\[\d+\] = "([^"]*)"/', $lua, $matches);

        return $matches[1];
    }

    public function test_a_very_long_build_list_keeps_the_first_of_each_name_in_place(): void
    {
        $names = $this->unitNames('u', 200_000);
        $lua = $this->copyOfOne(
            ['buildoptions' => ['123', ' U1 ', '0123', ...$names, '123']],
            ['menus' => ['a' => [
                ['op' => 'add', 'unit' => '123'],
                ...array_map(fn ($unit) => ['op' => 'remove', 'unit' => $unit], array_slice($names, 1000)),
            ]]],
        );
        $this->assertSame(['123', 'u1', '0123', ...array_slice($names, 1, 999)], $this->buildList($lua));
    }

    public function test_very_many_menu_changes_to_a_very_long_list_are_replayed(): void
    {
        $names = $this->unitNames('u', 50_000);
        $absent = $this->unitNames('n', 50_000);
        $ops = [
            ...array_map(fn ($unit) => ['op' => 'remove', 'unit' => $unit], $absent),
            ...array_map(fn ($unit) => ['op' => 'add', 'unit' => $unit], array_reverse($names)),
            ...array_map(fn ($unit) => ['op' => 'move', 'unit' => $unit, 'before' => 'u1'], array_slice($names, 1)),
            ['op' => 'remove', 'unit' => 'u2'],
            ['op' => 'move', 'unit' => 'u3', 'before' => null],
            ['op' => 'move', 'unit' => 'u4', 'before' => 'u4'],
            ['op' => 'move', 'unit' => 'u5', 'before' => 'gone'],
            ['op' => 'add', 'unit' => 'u2'],
            ...array_map(fn ($unit) => ['op' => 'remove', 'unit' => $unit], array_slice($names, 1000)),
        ];
        $lua = $this->copyOfOne(['buildoptions' => $names], ['menus' => ['a' => $ops]]);
        $this->assertSame([...array_slice($names, 5, 995), 'u1', 'u3', 'u4', 'u5', 'u2'], $this->buildList($lua));
    }

    public function test_very_many_field_changes_to_a_very_long_list_on_a_copy_are_written(): void
    {
        $patch = [];
        // A list position past the payload cap is refused, so each entry is
        // changed many times, spelled with a different number of zeros.
        for ($i = 0; $i < BarPack::PAYLOAD_CAP; $i++) {
            for ($zeros = 0; $zeros < 10; $zeros++) {
                $patch['w.'.str_repeat('0', $zeros).$i] = 2;
            }
        }
        $lua = $this->copyOfOne(['w' => array_fill(0, 30_000, 1)], ['overrides' => ['a' => $patch]]);
        $this->assertSame(BarPack::PAYLOAD_CAP, substr_count($lua, '] = 2,'));
        $this->assertSame(30_000 - BarPack::PAYLOAD_CAP, substr_count($lua, '] = 1,'));
    }

    // A project that would grow far past its own size.

    private const TOO_LARGE = 'Its Lua is too long or too deeply nested for a lobby.';

    /** These field changes to a copy, or to one of the game's own units. */
    private function changing(array $patch, bool $copy): array
    {
        return ['edits' => ['overrides' => ['a' => $patch]] + ($copy ? ['clones' => ['a' => ['key' => 'a', 'def' => $this->obj()]]] : [])];
    }

    private function assertTooLarge(array $project): void
    {
        $read = Project::read($this->payload($project));
        $this->assertNotNull($read);
        try {
            Compile::compile($read);
            $this->fail('The project was compiled.');
        } catch (TooLarge) {
            $this->assertSame([self::TOO_LARGE], LobbyCommands::commands($this->payload($project))['withheld']);
        }
    }

    private function nested(int $levels): mixed
    {
        $value = 1;
        for ($i = 0; $i < $levels; $i++) {
            $value = ['a' => $value];
        }

        return $value;
    }

    public function test_a_field_path_deeper_than_lua_reads_is_refused_before_it_is_built(): void
    {
        foreach ([true, false] as $copy) {
            $this->assertTooLarge($this->changing([implode('.', array_fill(0, 16_000, 'a')) => 1], $copy));
            $this->assertTooLarge($this->changing([implode('.', array_fill(0, 201, 'a')) => 1], $copy));
            $this->assertTooLarge($this->changing([implode('.', array_fill(0, 200, 'a')) => ['b' => 1]], $copy));
            $commands = $this->lobby($this->changing([implode('.', array_fill(0, 200, 'a')) => 1], $copy));
            $this->assertSame(200, substr_count($commands['chunks'][0]['lua'], 'a = '));
            $this->assertCount(1, $commands['lines']);
        }
    }

    public function test_a_long_path_through_a_list_position_is_still_offered(): void
    {
        $commands = $this->lobby($this->changing(['w.1.'.implode('.', array_fill(0, 298, 'a')) => 1], false));
        $this->assertCount(1, $commands['lines']);
    }

    public function test_a_value_nested_deeper_than_lua_reads_is_refused(): void
    {
        $this->assertTooLarge(['edits' => ['clones' => ['a' => ['key' => 'a', 'def' => $this->nested(400)]]]]);
        $this->assertTooLarge($this->changing(['b' => $this->nested(400)], false));
        $this->assertTooLarge($this->changing(['w.1' => $this->nested(400)], false));
    }

    public function test_indentation_stops_growing_and_the_packed_lua_is_the_same(): void
    {
        $lua = Lua::literal($this->payload($this->nested(40)), '');
        $this->assertStringContainsString("\n".str_repeat(' ', 60).'a', $lua);
        $this->assertDoesNotMatchRegularExpression('/^ {61}/m', $lua);
        // The innermost table has one entry on a line of its own too, so each closes after a comma.
        $this->assertSame(str_repeat('{ a = ', 40).'1'.str_repeat(', }', 40), BarPack::minify($lua));
    }

    public function test_far_list_positions_are_refused_once_no_lobby_could_hold_them(): void
    {
        $patch = [];
        for ($i = 0; $i < 40; $i++) {
            $patch["w{$i}.16000"] = 1;
        }
        $this->assertTooLarge($this->changing($patch, true));

        $one = $this->lobby($this->changing(['w.16000' => 1], true));
        $this->assertSame(['"1 unit added" is too long for one autohost command.'], $one['withheld']);
        $this->assertCount(1, $one['chunks']);
    }

    public function test_very_many_copies_of_one_name_are_withheld_without_compiling_them(): void
    {
        $clones = $patch = [];
        for ($i = 0; $i < 5000; $i++) {
            $clones["c{$i}"] = ['key' => 'armdup', 'def' => $this->obj()];
            $patch["f{$i}"] = 1;
        }
        $commands = $this->lobby(['edits' => ['clones' => $clones, 'overrides' => ['armdup' => $patch]]]);
        $this->assertSame(['More than one copy in this project is named armdup.'], $commands['withheld']);
        $this->assertSame([], $commands['lines']);
        $this->assertSame([], $commands['chunks']);
    }

    public function test_a_project_that_fills_every_slot_exactly_still_gets_its_lines(): void
    {
        $clones = [];
        for ($i = 10; $i < 40; $i++) {
            $clone = fn (int $pad) => ['key' => "arm{$i}", 'replacesGameUnit' => true, 'def' => ['list' => array_fill(0, 900, 1), 'pad' => str_repeat('x', $pad)]];
            $read = Project::read($this->payload(['edits' => ['clones' => ['a' => $clone(0)]]]));
            $used = strlen(BarPack::minify(Compile::compile($read)['chunks'][0]['lua']));
            $clones["c{$i}"] = $clone(intdiv(BarPack::LOBBY_BYTES, 30) - $used);
        }
        $commands = $this->lobby(['edits' => ['clones' => $clones]]);
        $this->assertSame([], $commands['withheld']);
        $this->assertCount(30, $commands['lines']);
        $this->assertSame(BarPack::PAYLOAD_CAP, strlen(explode(' ', $commands['lines'][29])[2]));

        $clones['more'] = ['key' => 'armmore', 'replacesGameUnit' => true, 'def' => ['pad' => str_repeat('x', 100_000)]];
        $this->assertTooLarge(['edits' => ['clones' => $clones]]);
    }

    /** @return array<string, int> Paths of 200 steps that share only the unit */
    private function separateDeepPaths(int $count): array
    {
        $patch = [];
        for ($i = 0; $i < $count; $i++) {
            $patch["p{$i}".str_repeat('.a', 199)] = 1;
        }

        return $patch;
    }

    public function test_very_many_deep_paths_are_refused_while_they_are_built(): void
    {
        foreach ([true, false] as $copy) {
            $project = $this->payload($this->changing($this->separateDeepPaths(1200), $copy));
            $read = Project::read($project);
            memory_reset_peak_usage();
            $before = memory_get_usage();
            try {
                Compile::compile($read);
                $this->fail('The project was compiled.');
            } catch (TooLarge) {
                // Every one of them takes over 100 MB on a copy, and more on a game's own unit.
                $this->assertLessThan(100_000_000, memory_get_peak_usage() - $before);
            }
        }
    }

    public function test_tables_made_on_the_way_to_a_field_are_counted_at_no_more_than_they_pack_to(): void
    {
        $least = (new \ReflectionClassConstant(Room::class, 'LEAST_BRANCH'))->getValue();
        $smallest = PHP_INT_MAX;
        foreach (['', 'a', '0', '-', 'end', 'é'] as $key) {
            foreach ([[], $this->obj(), ['b' => 1], [1]] as $table) {
                $pack = fn (array $entries) => strlen(BarPack::minify(Lua::literal($this->payload((object) $entries), '')));
                $smallest = min($smallest, $pack([$key => $table, 'z' => [[]]]) - $pack(['z' => [[]]]));
            }
        }
        $this->assertSame($smallest, $least);
    }

    public function test_a_patch_is_never_charged_more_than_it_packs_to(): void
    {
        $left = new \ReflectionProperty(Room::class, 'left');
        foreach ([['a.b.c' => 1], ['a' => 1], ['a.' => [], '.b' => null], $this->separateDeepPaths(20), ['a.b' => ['c' => [1]], 'a.d' => 'x', 'end.x y' => true]] as $patch) {
            $room = new Room;
            $tree = new PatchTree;
            foreach ($patch as $path => $value) {
                $tree->insert($path, $this->payload($value), $room);
            }
            $packed = strlen(BarPack::minify($tree->toLua('', $room)));
            $this->assertLessThanOrEqual($packed, BarPack::LOBBY_BYTES - $left->getValue($room));
        }
    }

    public function test_deep_indentation_does_not_take_memory_to_pack(): void
    {
        $lua = str_repeat(str_repeat(' ', 60)."abcdefgh = 1,\n", 60_000);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $packed = BarPack::minify($lua);
        // An item for each character would be over 64 MB of the array alone.
        $this->assertLessThan(40_000_000, memory_get_peak_usage() - $before);
        $this->assertSame(rtrim(str_repeat('abcdefgh = 1, ', 60_000)), $packed);
    }

    public function test_runs_of_spaces_and_words_are_read_as_their_characters_would_be(): void
    {
        $this->assertSame('x = "a\\  b  " y = [[ c    d ]] z', BarPack::minify("x  =   \"a\\  b  \"\n    y = [[ c    d ]]  --  gone   end\n   z  "));
        $this->assertSame("x = 'a\\nabc' y", BarPack::minify("  x = 'a\\nabc'  \u{A0}  y"));
    }

    public function test_room_never_charges_more_than_the_packed_lua_takes(): void
    {
        $values = [
            null, true, false, 0, 7, -1.5, 1e21, '', 'x', "a\n\"b\\\0", 'Танк', [], $this->obj(), [[]], [1], [null, true, 'a', [1, 2]],
            array_fill(0, 30, 1), $this->obj(['a' => 1]), $this->obj(['1' => 1, 'end' => 2, 'a b' => 3, '-4' => 4, '' => 5]), $this->nested(150),
            ['weapons' => [['name' => 'x', 'on' => false], ['name' => 'y', 'damage' => ['default' => 1]]], 'long' => str_repeat('y', 80)],
        ];
        $left = new \ReflectionProperty(Room::class, 'left');
        foreach ([...$values, $values] as $value) {
            $value = $this->payload($value);
            $room = new Room;
            $room->value($value);
            $packed = strlen(BarPack::minify(Lua::literal($value, '')));
            $this->assertLessThanOrEqual($packed, BarPack::LOBBY_BYTES - $left->getValue($room), json_encode($value));
        }
    }

    public function test_the_page_says_why_a_project_too_large_for_a_lobby_has_no_commands(): void
    {
        $commands = $this->lobby($this->changing(['w.16001' => 1], true));
        $html = Blade::render('<x-gallery.lobby-commands :commands="$commands" />', ['commands' => $commands]);
        $this->assertStringContainsString('Autohost commands', $html);
        $this->assertStringContainsString(self::TOO_LARGE, $html);
        $this->assertStringNotContainsString('Read the Lua', $html);
    }

    public function test_the_change_list_notes_a_value_too_large_to_show(): void
    {
        $payload = $this->payload($this->changing(['deep' => $this->nested(300), 'fine' => $this->nested(2)], false));
        $html = Blade::render('<x-gallery.project-changes :payload="$payload" />', ['payload' => $payload]);
        $this->assertSame(1, substr_count($html, 'Too long or too deeply nested to show here.'));
        $this->assertStringContainsString('a = { a = 1 }', $html);
        $this->assertStringContainsString('Changes 2 fields on 1 unit.', $html);
    }

    // lua.ts

    public function test_lua_numbers_are_written_as_javascript_writes_them(): void
    {
        $this->assertSame('5', Lua::literal(5.0, ''));
        $this->assertSame('0.1', Lua::literal(0.1, ''));
        $this->assertSame('1e21', Lua::literal(1e21, ''));
        $this->assertSame('1e-7', Lua::literal(1e-7, ''));
        $this->assertSame('10000000000000000', Lua::literal(1e16, ''));
    }

    public function test_lua_strings_escape_control_characters_with_three_digits(): void
    {
        $this->assertSame('"a\\000" ', Lua::string("a\0").' ');
        $this->assertSame('"\\0005"', Lua::string("\0".'5'));
        $this->assertSame('"q\\"\\\\\\n"', Lua::string("q\"\\\n"));
    }

    public function test_lua_tables_sort_keys_and_inline_small_scalar_tables(): void
    {
        $this->assertSame('{ [1] = "a", [2] = 2 }', Lua::literal(['a', 2], ''));
        $this->assertSame('{ [3] = 1, a = 1, b = true, ["c d"] = nil, ["repeat"] = 2 }', Lua::literal(
            Json::decode('{"repeat":2,"b":true,"a":1,"c d":null,"3":1}'),
            '',
        ));
        $long = Lua::literal(Json::decode('{"a":{"b":1}}'), '');
        $this->assertSame("{\n  a = { b = 1 },\n}", $long);
    }
}
