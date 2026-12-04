<?php

use App\Jobs\AnalyzeMatchWithAI;
use App\Models\DotaMatch;
use App\Models\Member;
use App\Services\Analysis\MatchAnalysisPipeline;
use App\Services\FonnteService;
use App\Services\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\mock;

uses(RefreshDatabase::class);

test('AI analysis bails out for non-general matches without running the pipeline or sending messages', function () {
    $members = collect(range(1, 3))->map(fn () => Member::factory()->create(['destination' => 'telegram']));

    $match = DotaMatch::factory()->midwayOfMadness()->create([
        'members' => $members->pluck('id')->all(),
        'parse_status' => 'parsed',
    ]);

    $pipeline = mock(MatchAnalysisPipeline::class);
    $pipeline->shouldNotReceive('analyze');

    $fonnte = mock(FonnteService::class);
    $fonnte->shouldNotReceive('sendMessage');

    $telegram = mock(TelegramService::class);
    $telegram->shouldNotReceive('sendMessage');

    (new AnalyzeMatchWithAI($match))->handle($pipeline, $fonnte, $telegram);

    expect($match->refresh()->ai_analysis ?? null)->toBeNull();
});
