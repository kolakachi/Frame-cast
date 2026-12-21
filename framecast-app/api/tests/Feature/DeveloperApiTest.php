<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateWithJwt;
use App\Jobs\GenerateScriptJob;
use App\Models\ApiKey;
use App\Models\ApiQuote;
use App\Models\AuthSession;
use App\Models\Project;
use App\Services\Generation\Image\ScenePrompt;
use App\Models\ScheduledPost;
use App\Models\Scene;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Auth\JwtService;
use App\Services\CreditService;
use App\Services\WorkspaceUsageService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Bus, DB, Http, Redis, Schema};
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsDeveloperSchema;
use Tests\TestCase;

/**
 * The developer API, end to end over HTTP: an API key reaches exactly this
 * namespace and nothing else; a video is quoted, created against the quote,
 * polled and fetched; and every way a quote can be misused is refused
 * without spending anything.
 *
 * Deliberately uses a fresh in-memory DB, never the configured application database.
 */
class DeveloperApiTest extends TestCase
{
    use BuildsDeveloperSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'dev_api_test', 'database.connections.dev_api_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        DB::purge('dev_api_test');
        config(['cache.default' => 'array', 'app.frontend_url' => 'https://app.test', 'services.posthog.key' => '']);
        Bus::fake();
        Http::preventStrayRequests();
        Redis::shouldReceive('get')->andReturn(null);

        $this->buildDeveloperSchema();
        if (getenv('PHASE_A_ACCOUNTING_TESTS') === '1') $this->enableOperationAccounting();

        $usage = $this->createMock(WorkspaceUsageService::class);
        $usage->method('hasExceededApiBudget')->willReturn(false);
        $usage->method('exportsRemaining')->willReturn(10);
        $this->instance(WorkspaceUsageService::class, $usage);
    }

    /** @return array{0: Workspace, 1: User, 2: string} workspace, owner, plaintext key */
    private function tenant(string $tier = 'creator', int $credits = 500): array
    {
        $ws = Workspace::query()->create(['name' => 'Acme', 'plan_tier' => $tier, 'plan_status' => 'active', 'status' => 'active', 'credits_monthly' => $credits]);
        $u = User::query()->create(['email' => uniqid().'@acme.test', 'name' => 'Owner', 'role' => 'owner', 'status' => 'active']);
        $u->forceFill(['workspace_id' => $ws->getKey()])->save();
        DB::table('workspace_memberships')->insert(['workspace_id' => $ws->id, 'user_id' => $u->id, 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        [, $plain] = ApiKey::issue((int) $ws->getKey(), (int) $u->getKey(), 'Test');

        return [$ws->fresh(), $u->fresh(), $plain];
    }

    private function sessionToken(User $u, Workspace $ws): string
    {
        $session = AuthSession::query()->create(['user_id' => $u->getKey(), 'workspace_id' => $ws->getKey()]);

        return app(JwtService::class)->issue($u, $ws, $session);
    }

    private function quote(string $key, array $overrides = []): TestResponse
    {
        return $this->withToken($key)->postJson('/api/developer/v1/quotes', $overrides + [
            'source_type' => 'prompt',
            'content' => 'Three reasons a standing desk pays for itself within a month, told as a story.',
            'visual_mode' => 'stock',
            'duration_seconds' => 30,
        ]);
    }

    private function create(string $key, string $quoteId, string $idem = 'req-1'): TestResponse
    {
        return $this->withToken($key)->postJson('/api/developer/v1/videos', ['quote_id' => $quoteId, 'idempotency_key' => $idem]);
    }

    /** A user whose home is elsewhere, holding a membership on $ws. Returns the user and a key they issued for $ws. */
    private function member(Workspace $ws, string $role): array
    {
        $home = Workspace::query()->create(['name' => 'Home', 'plan_tier' => 'free', 'status' => 'active']);
        $u = User::query()->create(['email' => uniqid().'@member.test', 'name' => 'Member', 'role' => 'owner', 'status' => 'active']);
        $u->forceFill(['workspace_id' => $home->getKey()])->save();
        DB::table('workspace_memberships')->insert(['workspace_id' => $ws->id, 'user_id' => $u->id, 'role' => $role, 'created_at' => now(), 'updated_at' => now()]);
        [, $plain] = ApiKey::issue((int) $ws->getKey(), (int) $u->getKey(), 'Member key');

        return [$u->fresh(), $plain];
    }

    public function test_api_videos_have_no_captions_or_music_unless_asked(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant('creator', 5000);
        DB::table('voice_profiles')->insert(['workspace_id' => null, 'provider' => 'google', 'name' => 'Kore', 'language' => 'en', 'provider_voice_key' => 'Kore', 'status' => 'active', 'is_cloned' => false, 'created_at' => now(), 'updated_at' => now()]);
        $body = ['scenes' => [['line' => 'The ship came in slowly.', 'visual' => 'Wide: a three-master entering harbour at dusk.']], 'visual_mode' => 'ai_images'];
        \Illuminate\Support\Facades\Event::fake([\App\Events\GenerationProgressed::class]);
        $ai = \Mockery::mock(\App\Services\Generation\AI\AIGenerationAdapter::class);
        $ai->shouldNotReceive('generate');
        $make = function (array $extra) use ($key, $body, $ai): Scene {
            $q = $this->withToken($key)->postJson('/api/developer/v1/quotes', $body + $extra)->assertStatus(201);
            $id = $this->create($key, $q->json('data.quote_id'), 'cap-'.json_encode($extra))->assertStatus(202)->json('data.video.id');
            Project::query()->whereKey($id)->update(['script_text' => 'The ship came in slowly.', 'default_voice_settings_json' => json_encode(['voice_id' => 'Kore'])]);
            app()->call([new \App\Jobs\BreakdownScenesJob($id), 'handle'], ['aiGeneration' => $ai]);

            return Scene::query()->where('project_id', $id)->firstOrFail();
        };

        $this->assertSame(['enabled' => false], $make(['captions' => false])->caption_settings_json, 'asked off: no scene shows captions');
        // Off unless asked for (owner, 2026-12-21), and no music is picked on the caller's behalf.
        \App\Models\Asset::query()->create(['workspace_id' => $ws->id, 'asset_type' => 'music', 'title' => 'Calm', 'storage_url' => 'https://cdn.test/calm.mp3', 'tags' => ['calm']]);
        $plain = $make([]);
        $this->assertSame(['enabled' => false], $plain->caption_settings_json, 'off by default');
        $this->assertNull(Project::query()->find($plain->project_id)->music_asset_id, 'no music by default');
        $this->assertNotSame(false, data_get($make(['captions' => true])->caption_settings_json, 'enabled'), 'asked on');
    }

    /** A drama showrunner's shot list (owner, 2026-12-18): each scene made as written, priced exactly. */
    public function test_a_shot_list_is_quoted_exactly_and_each_scene_is_made_as_written(): void
    {
        // More quotes here than a minute's write allowance: the limits are pinned elsewhere.
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant('creator', 5000);
        DB::table('voice_profiles')->insert([
            ['workspace_id' => null, 'provider' => 'google', 'name' => 'Kore', 'language' => 'en', 'provider_voice_key' => 'Kore', 'status' => 'active', 'is_cloned' => false, 'created_at' => now(), 'updated_at' => now()],
            ['workspace_id' => null, 'provider' => 'google', 'name' => 'Puck', 'language' => 'en', 'provider_voice_key' => 'Puck', 'status' => 'active', 'is_cloned' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $ada = \App\Models\Character::query()->create(['workspace_id' => $ws->id, 'name' => 'Ada', 'status' => 'active']);
        $bo = \App\Models\Character::query()->create(['workspace_id' => $ws->id, 'name' => 'Bo', 'status' => 'active']);
        $other = $this->tenant()[0];
        $theirs = \App\Models\Character::query()->create(['workspace_id' => $other->id, 'name' => 'Theirs', 'status' => 'active']);
        $shots = [
            ['visual' => 'Wide: a Lagos kitchen at night, Ada alone at the counter, a phone lights up.', 'duration_seconds' => 4, 'motion' => 'slow push in'],
            ['line' => 'Who gave you this number?', 'visual' => 'MCU, Ada lifts the phone, eyes narrowing.', 'character_id' => $ada->id, 'voice_id' => 'Kore', 'duration_seconds' => 5],
            ['line' => 'Check the photo I just sent.', 'visual' => 'Two-shot: Bo shows Ada the phone screen, a photo loading.', 'character_ids' => [$bo->id, $ada->id], 'voice_id' => 'Puck', 'label' => 'The photo'],
        ];
        $body = ['scenes' => $shots, 'visual_mode' => 'ai_video', 'animate_tier' => 'happywan', 'animate_quality' => '480p'];

        $q = $this->withToken($key)->postJson('/api/developer/v1/quotes', $body)->assertStatus(201);
        $images = app(\App\Services\Generation\Image\ImageAdapterFactory::class);
        // Shot 1: still + 4 s HappyWan 480p, silent. Shot 2: still + 5 s, a line. Shot 3: still + its pacing length, a line.
        // Shots 2 and 3 have a character and a line, so they are spoken: HappyWan says them in the clip, with no lip-sync.
        $expected = $images->costFor(null) * 3 + CreditService::animationCost('happywan', '480p', 4) + CreditService::animationCost('happywan', '480p', 5) + CreditService::animationCost('happywan', '480p', \App\Services\AnimatedShotPlan::requestSeconds(null)) + 3 + 3;
        $this->assertSame(3, $q->json('data.scenes.min'));
        $this->assertSame(3, $q->json('data.scenes.max'));
        $this->assertSame($expected, $q->json('data.credits.min'), 'known scenes: their own price');
        $this->assertSame((int) ceil($expected * 1.1), $q->json('data.credits.max'), 'a tenth held over it');
        $this->assertSame(0, $q->json('data.credits.breakdown.per_scene.0.voice'), 'a silent shot is not voiced');
        $this->assertSame(0, $q->json('data.credits.breakdown.per_scene.0.lipsync'), 'a silent shot is not lip-synced');
        $this->assertSame(0, $q->json('data.credits.breakdown.per_scene.1.lipsync'), "a character's line is spoken by HappyWan itself: no lip-sync");
        $this->assertSame(0, $q->json('data.credits.breakdown.lip_sync'));
        $this->assertSame(2, $q->json('data.credits.breakdown.spoken_scenes'));
        $b = $q->json('data.credits.breakdown');
        $this->assertSame($q->json('data.credits.min'), $b['script_and_breakdown'] + $b['export'] + array_sum(array_column($b['per_scene'], 'visual')) + array_sum(array_column($b['per_scene'], 'voice')) + $b['lip_sync']);
        $this->assertStringContainsString('spoken_voice "ours"', $b['notes'][0], 'the quote says the clip speaks the line, and in whose voice');
        // On a model that cannot speak, the same spoken line is lip-synced (12 credits a second), as its own line.
        $synced = $this->withToken($key)->postJson('/api/developer/v1/quotes', ['scenes' => [$shots[1]], 'animate_tier' => 'seedance_lite', 'animate_quality' => null] + $body)->assertStatus(201);
        $this->assertSame(60, $synced->json('data.credits.breakdown.per_scene.0.lipsync'), 'its 5 s clip lip-synced');
        $this->assertSame(60, $synced->json('data.credits.breakdown.lip_sync'));
        $this->assertStringContainsString('delivery: "narration"', $synced->json('data.credits.breakdown.notes.0'));
        // Told to be narration, the same line is a voiceover and costs no sync.
        $narrated = $this->withToken($key)->postJson('/api/developer/v1/quotes', ['scenes' => [array_merge($shots[1], ['delivery' => 'narration'])]] + $body)->assertStatus(201);
        $this->assertSame(0, $narrated->json('data.credits.breakdown.per_scene.0.lipsync'));

        $id = $this->create($key, $q->json('data.quote_id'))->assertStatus(202)->json('data.video.id');
        $project = Project::query()->findOrFail($id);
        $this->assertSame('script', $project->source_type);
        $this->assertFalse((bool) $project->allow_script_edit, 'the lines are said word for word');
        $this->assertSame("Who gave you this number?\n\nCheck the photo I just sent.", $project->source_content_raw);
        $this->assertSame('480p', $project->visual_brief['animate_quality']);
        $this->assertSame('happywan', $project->visual_brief['animate_tier']);
        $this->assertCount(3, $project->visual_brief['planned_scenes']);

        // The scene step makes these scenes as given: no AI split.
        $project->forceFill(['script_text' => $project->source_content_raw, 'default_voice_settings_json' => ['voice_id' => 'Kore']])->save();
        $ai = \Mockery::mock(\App\Services\Generation\AI\AIGenerationAdapter::class);
        $ai->shouldNotReceive('generate');
        \Illuminate\Support\Facades\Event::fake([\App\Events\GenerationProgressed::class]);
        app()->call([new \App\Jobs\BreakdownScenesJob($id), 'handle'], ['aiGeneration' => $ai]);
        $scenes = Scene::query()->where('project_id', $id)->orderBy('scene_order')->get();
        $this->assertCount(3, $scenes);
        $this->assertSame('', (string) $scenes[0]->script_text);
        $this->assertSame('Wide: a Lagos kitchen at night, Ada alone at the counter, a phone lights up.', $scenes[0]->visual_prompt);
        $this->assertSame(['planned_duration' => 4, 'planned_motion' => 'slow push in'], $scenes[0]->image_generation_settings_json);
        $this->assertSame((int) $ada->id, (int) $scenes[1]->character_id);
        $this->assertNull($scenes[1]->character_ids, 'one person is a plain character');
        $this->assertSame((int) $bo->id, (int) $scenes[2]->character_id, 'the first of a two-shot leads');
        $this->assertSame([(int) $bo->id, (int) $ada->id], $scenes[2]->character_ids, 'everyone in the two-shot is kept');
        $this->assertSame('Puck', $scenes[2]->voice_settings_json['voice_id'], "each character's own voice");
        $this->assertSame('spoken', $scenes[1]->voice_settings_json['delivery'], 'the character on screen says the line');
        $this->assertSame('ours', $scenes[1]->voice_settings_json['spoken_voice'], 'in our voice unless the shot asks for the model\'s');
        $this->assertSame(5, $scenes[2]->image_generation_settings_json['planned_duration'], 'a spoken HappyWan clip is long enough for its line');
        $this->assertSame('narration', $scenes[0]->voice_settings_json['delivery'], 'a silent shot is narration (silence)');
        $this->assertSame('Kore', $scenes[0]->voice_settings_json['voice_id'], 'the default where none is given');
        $this->assertSame('The photo', $scenes[2]->label);
        Bus::assertDispatched(\App\Jobs\GenerateVisualBriefJob::class);

        // A short line keeps the scene at its written length (its clip is that long); a longer one stretches it.
        foreach ([[1, 1.88, 5.0], [2, 6.5, 6.5]] as [$i, $read, $expectedLength]) {
            $tts = \Mockery::mock(\App\Services\Generation\TTS\TTSAdapter::class);
            $tts->shouldReceive('synthesize')->once()->andReturn(['audio_url' => 'minio://read.mp3', 'duration_seconds' => $read, 'provider_key' => 'test', 'provider_voice_id' => 'Kore']);
            $this->app->instance(\App\Services\Generation\TTS\TTSAdapter::class, $tts);
            app()->call([new \App\Jobs\GenerateTTSJob($id, [$scenes[$i]->id], false), 'handle']);
            $this->assertEqualsWithDelta($expectedLength, (float) $scenes[$i]->fresh()->duration_seconds, 0.01, "scene $i length");
        }

        // Refused without spending: another workspace's character, an unknown voice, a resolution the model lacks, no line at all.
        $this->withToken($key)->postJson('/api/developer/v1/quotes', ['scenes' => [['line' => 'Hi there.', 'visual' => 'A wave.', 'character_id' => $theirs->id]]] + $body)
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_character');
        $this->withToken($key)->postJson('/api/developer/v1/quotes', ['scenes' => [['line' => 'Hi there.', 'visual' => 'A wave.', 'character_ids' => [$ada->id, $theirs->id]]]] + $body)
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_character')->assertJsonPath('error.context.character_id', $theirs->id);
        $this->withToken($key)->postJson('/api/developer/v1/quotes', ['scenes' => [['line' => 'Hi there.', 'visual' => 'A wave.', 'voice_id' => 'nope']]] + $body)
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_voice');
        $this->withToken($key)->postJson('/api/developer/v1/quotes', ['animate_quality' => '4k'] + $body)
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_animate_quality');
        $this->withToken($key)->postJson('/api/developer/v1/quotes', ['scenes' => [['visual' => 'A silent wave.']]] + $body)
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_scenes');
        $this->withToken($key)->postJson('/api/developer/v1/quotes', ['scenes' => [['line' => 'Hi.', 'visual' => 'A wave.'], ['visual' => 'Ada nods.', 'delivery' => 'spoken']]] + $body)
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_scenes')->assertJsonPath('error.context.scene', 2);
        $this->withToken($key)->postJson('/api/developer/v1/quotes', ['scenes' => [['line' => 'Hi.', 'visual' => 'A wave.', 'delivery' => 'spoken']], 'visual_mode' => 'ai_images'])
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_scenes');
    }

    public function test_capabilities_list_each_video_model_with_its_resolutions(): void
    {
        [, , $key] = $this->tenant();
        $m = $this->withToken($key)->getJson('/api/developer/v1/capabilities')->assertOk()->json('data.video.animate_models.happywan');
        $this->assertSame('HappyWan', $m['label']);
        $this->assertSame(['480p' => 22, '720p' => 44, '1080p' => 87], $m['qualities'], 'HappyWan at cost: $0.05/$0.10/$0.20 a second at 1.15 cents a credit');
        $this->assertSame('720p', $m['default_quality']);
        $this->assertTrue($m['makes_sound']);
        $this->assertContains('happywan', $this->withToken($key)->getJson('/api/developer/v1/capabilities')->json('data.video.animate_tiers'));
        // An ai_video quote names the resolution and is priced at it.
        $low = $this->quote($key, ['visual_mode' => 'ai_video', 'animate_tier' => 'happywan', 'animate_quality' => '480p'])->assertStatus(201)->json('data.credits.max');
        $high = $this->quote($key, ['visual_mode' => 'ai_video', 'animate_tier' => 'happywan', 'animate_quality' => '1080p'])->assertStatus(201)->json('data.credits.max');
        $this->assertGreaterThan($low, $high);
    }

    public function test_a_revoked_membership_ends_the_key(): void
    {
        [$ws] = $this->tenant();
        [$u, $key] = $this->member($ws, 'admin');
        $this->withToken($key)->getJson('/api/developer/v1/capabilities')->assertOk()->assertJsonPath('data.plan', 'creator')->assertJsonPath('data.default_path.video', 'weave');

        DB::table('workspace_memberships')->where('user_id', $u->id)->update(['revoked_at' => now()]);
        $this->withToken($key)->getJson('/api/developer/v1/capabilities')->assertStatus(401);
    }

    public function test_an_inactive_issuer_ends_the_key(): void
    {
        [, $u, $key] = $this->tenant();
        $u->forceFill(['status' => 'suspended'])->save();
        $this->withToken($key)->getJson('/api/developer/v1/capabilities')->assertStatus(401);
    }

    public function test_a_suspended_workspace_or_agency_blocks_the_key(): void
    {
        [$ws, , $key] = $this->tenant();
        $ws->forceFill(['status' => 'suspended'])->save();
        $this->withToken($key)->getJson('/api/developer/v1/capabilities')->assertStatus(403)->assertJsonPath('error.code', 'workspace_suspended');

        // A client workspace of a suspended agency is suspended with it.
        [$agency, $owner] = $this->tenant('agency');
        $client = Workspace::query()->create(['name' => 'Client', 'plan_tier' => 'agency', 'plan_status' => 'active', 'status' => 'active', 'credits_monthly' => 100]);
        $client->forceFill(['parent_workspace_id' => $agency->getKey()])->save();
        [, $clientKey] = ApiKey::issue((int) $client->getKey(), (int) $owner->getKey(), 'Client key');
        $this->withToken($clientKey)->getJson('/api/developer/v1/capabilities')->assertOk();
        $agency->forceFill(['status' => 'suspended'])->save();
        $this->withToken($clientKey)->getJson('/api/developer/v1/capabilities')->assertStatus(403)->assertJsonPath('error.code', 'workspace_suspended');
    }

    public function test_a_client_viewer_seat_can_read_but_not_spend(): void
    {
        [$ws] = $this->tenant();
        [, $key] = $this->member($ws, User::ROLE_CLIENT_VIEWER);
        $this->withToken($key)->getJson('/api/developer/v1/capabilities')->assertOk();
        $this->quote($key)->assertStatus(403)->assertJsonPath('error.code', 'client_seat_read_only');
        $this->assertSame(0, ApiQuote::query()->count());
    }

    public function test_key_management_is_owner_or_admin_only(): void
    {
        [$ws, $owner] = $this->tenant();
        [$editor] = $this->member($ws, 'editor');

        $asEditor = fn () => $this->withToken($this->sessionToken($editor, $ws));
        $asEditor()->getJson('/api/v1/api-keys')->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
        $asEditor()->postJson('/api/v1/api-keys', ['name' => 'Sneaky'])->assertStatus(403);
        $existing = ApiKey::query()->where('workspace_id', $ws->id)->value('id');
        $asEditor()->deleteJson('/api/v1/api-keys/'.$existing)->assertStatus(403);
        $this->assertNull(ApiKey::query()->find($existing)->revoked_at);

        $asOwner = fn () => $this->withToken($this->sessionToken($owner, $ws));
        $asOwner()->getJson('/api/v1/api-keys')->assertOk();

        // A platform admin manages the keys of the workspace they are in.
        $owner->forceFill(['role' => 'super_admin'])->save();
        $asOwner()->getJson('/api/v1/api-keys')->assertOk();
        $owner->forceFill(['role' => 'owner'])->save();
        $created = $asOwner()->postJson('/api/v1/api-keys', ['name' => 'CI'])->assertStatus(201);
        $this->assertStringStartsWith('wyv_live_', $created->json('data.key'));
        $asOwner()->deleteJson('/api/v1/api-keys/'.$created->json('data.id'))->assertOk();
    }

    public function test_five_active_keys_is_the_limit(): void
    {
        [$ws, $owner] = $this->tenant(); // one key already issued
        $asOwner = fn () => $this->withToken($this->sessionToken($owner, $ws));
        $ids = [];
        for ($i = 0; $i < 4; $i++) {
            $ids[] = $asOwner()->postJson('/api/v1/api-keys', ['name' => "Key $i"])->assertStatus(201)->json('data.id');
        }
        $asOwner()->postJson('/api/v1/api-keys', ['name' => 'Sixth'])->assertStatus(422)->assertJsonPath('error.code', 'too_many_keys');
        $asOwner()->deleteJson('/api/v1/api-keys/'.$ids[0])->assertOk();
        $asOwner()->postJson('/api/v1/api-keys', ['name' => 'Sixth'])->assertStatus(201);
    }

    /** 2026-12-14: five old ChatGPT connections filled the limit and the owner could not make a key. */
    public function test_connected_apps_do_not_count_toward_the_key_limit(): void
    {
        [$ws, $owner] = $this->tenant(); // one key already issued
        $client = \App\Models\OAuth\OAuthClient::query()->create(['id' => 'wyvc_test', 'name' => 'ChatGPT', 'redirect_uris' => ['https://chat.openai.com/cb']]);
        for ($i = 0; $i < 5; $i++) {
            [$key] = ApiKey::issue((int) $ws->getKey(), (int) $owner->getKey(), 'ChatGPT');
            \App\Models\OAuth\OAuthGrant::query()->create(['client_id' => $client->getKey(), 'user_id' => $owner->getKey(), 'workspace_id' => $ws->getKey(), 'api_key_id' => $key->getKey(), 'scopes' => ['videos']]);
        }
        $asOwner = fn () => $this->withToken($this->sessionToken($owner, $ws));
        for ($i = 0; $i < 4; $i++) $asOwner()->postJson('/api/v1/api-keys', ['name' => "Key $i"])->assertStatus(201);
        $asOwner()->postJson('/api/v1/api-keys', ['name' => 'Sixth'])->assertStatus(422)->assertJsonPath('error.code', 'too_many_keys');
    }

    public function test_reads_and_writes_are_limited_separately_per_key(): void
    {
        config(['developer.limits.reads_per_minute' => 3, 'developer.limits.writes_per_minute' => 2]);
        [, , $key] = $this->tenant();

        for ($i = 0; $i < 3; $i++) {
            $this->withToken($key)->getJson('/api/developer/v1/capabilities')->assertOk()
                ->assertHeader('X-RateLimit-Limit', '3')->assertHeader('X-RateLimit-Remaining', (string) (2 - $i));
        }
        $this->withToken($key)->getJson('/api/developer/v1/capabilities')->assertStatus(429)
            ->assertJsonPath('error.code', 'rate_limited')->assertJsonPath('error.context.bucket', 'reads')
            ->assertHeader('Retry-After');

        // A polling limit never blocks a write, and vice versa.
        $this->quote($key)->assertStatus(201);
        $this->quote($key)->assertStatus(201);
        $this->quote($key)->assertStatus(429)->assertJsonPath('error.context.bucket', 'writes');
    }

    public function test_the_workspace_limit_is_shared_across_keys(): void
    {
        config(['developer.limits.reads_per_minute' => 10, 'developer.limits.workspace_reads_per_minute' => 3]);
        [$ws, $owner, $keyA] = $this->tenant();
        [, $keyB] = ApiKey::issue((int) $ws->getKey(), (int) $owner->getKey(), 'Second');

        $this->withToken($keyA)->getJson('/api/developer/v1/capabilities')->assertOk();
        $this->withToken($keyA)->getJson('/api/developer/v1/capabilities')->assertOk();
        $this->withToken($keyB)->getJson('/api/developer/v1/capabilities')->assertOk();
        $this->withToken($keyB)->getJson('/api/developer/v1/capabilities')->assertStatus(429);

        // Another workspace is unaffected.
        [, , $other] = $this->tenant();
        $this->withToken($other)->getJson('/api/developer/v1/capabilities')->assertOk();
    }

    public function test_in_flight_videos_are_capped_per_workspace(): void
    {
        config(['developer.limits.max_active_videos' => 2]);
        [, , $key] = $this->tenant();

        $first = $this->create($key, $this->quote($key)->json('data.quote_id'), 'a')->assertStatus(202)->json('data.video.id');
        $this->create($key, $this->quote($key)->json('data.quote_id'), 'b')->assertStatus(202);
        $quoteId = $this->quote($key)->json('data.quote_id');
        $this->create($key, $quoteId, 'c')->assertStatus(429)->assertJsonPath('error.code', 'too_many_active_videos');
        $this->assertNull(ApiQuote::query()->findOrFail($quoteId)->consumed_at, 'a refused create gives the quote back');

        Project::withoutEvents(fn () => Project::query()->whereKey($first)->update(['status' => 'ready_for_review']));
        $this->create($key, $quoteId, 'c')->assertStatus(202);
    }

    public function test_an_expired_key_is_refused_with_its_own_code(): void
    {
        [$ws, $owner] = $this->tenant();
        [$key, $plain] = ApiKey::issue((int) $ws->getKey(), (int) $owner->getKey(), 'Pilot', now()->addDay());
        $this->withToken($plain)->getJson('/api/developer/v1/capabilities')->assertOk()
            ->assertJsonPath('data.key.name', 'Pilot');
        $key->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->withToken($plain)->getJson('/api/developer/v1/capabilities')->assertStatus(401)->assertJsonPath('error.code', 'api_key_expired');
    }

    public function test_rotation_replaces_the_secret_and_keeps_the_limits(): void
    {
        [$ws, $owner] = $this->tenant();
        $asOwner = fn () => $this->withToken($this->sessionToken($owner, $ws));
        $created = $asOwner()->postJson('/api/v1/api-keys', ['name' => 'CI', 'expires_in_days' => 30, 'spend_cap_credits' => 200])->assertStatus(201);
        $oldPlain = $created->json('data.key');
        $this->withToken($oldPlain)->getJson('/api/developer/v1/capabilities')->assertOk()->assertJsonPath('data.key.spend_cap_credits', 200);

        $rotated = $asOwner()->postJson('/api/v1/api-keys/'.$created->json('data.id').'/rotate')->assertStatus(201);
        $this->assertNotSame($oldPlain, $rotated->json('data.key'));
        $this->assertSame($created->json('data.id'), $rotated->json('data.rotated_from_id'));
        $this->assertSame(200, $rotated->json('data.spend_cap_credits'));
        $this->assertNotNull($rotated->json('data.expires_at'));

        $this->withToken($oldPlain)->getJson('/api/developer/v1/capabilities')->assertStatus(401);
        $this->withToken($rotated->json('data.key'))->getJson('/api/developer/v1/capabilities')->assertOk()->assertJsonPath('data.key.name', 'CI');
        $this->assertSame(2, ApiKey::query()->where('workspace_id', $ws->id)->whereNull('revoked_at')->count(), 'the tenant key plus the rotated one');
        $asOwner()->postJson('/api/v1/api-keys/'.$created->json('data.id').'/rotate')->assertStatus(404);
    }

    public function test_a_keys_monthly_spend_cap_blocks_a_create_that_would_exceed_it(): void
    {
        [$ws, $owner] = $this->tenant();
        [, $plain] = ApiKey::issue((int) $ws->getKey(), (int) $owner->getKey(), 'Capped', null, 60);

        $first = $this->create($plain, $this->quote($plain)->json('data.quote_id'), 'a')->assertStatus(202)->json('data.video.id');
        DB::table('credit_ledger')->insert((\App\Services\Developer\OperationAccounting::enabled() ? ['api_key_id' => ApiKey::resolve($plain)->id] : []) + ['workspace_id' => $ws->id, 'project_id' => $first, 'operation' => 'tts', 'credits' => 45, 'created_at' => now(), 'updated_at' => now()]);
        $this->withToken($plain)->getJson('/api/developer/v1/capabilities')->assertOk()->assertJsonPath('data.key.spent_this_month', 45);

        $quote = $this->quote($plain);
        $this->assertGreaterThan(15, (int) $quote->json('data.credits.max'), 'a quote that fits under the cap alone but not after 45 spent');
        $this->assertLessThanOrEqual(60, (int) $quote->json('data.credits.max'));
        $this->create($plain, $quote->json('data.quote_id'), 'b')->assertStatus(402)
            ->assertJsonPath('error.code', 'key_spend_cap_reached')
            ->assertJsonPath('error.context.spent_this_month', 45);
        $this->assertNull(ApiQuote::query()->findOrFail($quote->json('data.quote_id'))->consumed_at);

        // Last month's spend does not count.
        DB::table('credit_ledger')->where('project_id', $first)->update(['created_at' => now()->subMonth()->startOfMonth()]);
        $this->create($plain, $quote->json('data.quote_id'), 'b')->assertStatus(202);
    }

    public function test_voices_are_the_catalogue_plus_the_workspaces_own(): void
    {
        [$ws, , $key] = $this->tenant();
        [$other] = $this->tenant();
        DB::table('voice_profiles')->insert([
            ['workspace_id' => null, 'provider' => 'google', 'name' => 'Kore', 'language' => 'en', 'gender_label' => 'female', 'provider_voice_key' => 'Kore', 'status' => 'active', 'is_cloned' => false, 'created_at' => now(), 'updated_at' => now()],
            ['workspace_id' => null, 'provider' => 'openai', 'name' => 'Alloy', 'language' => 'en', 'gender_label' => 'neutral', 'provider_voice_key' => 'alloy', 'status' => 'active', 'is_cloned' => false, 'created_at' => now(), 'updated_at' => now()],
            ['workspace_id' => $ws->id, 'provider' => 'chatterbox', 'name' => 'My clone', 'language' => 'en', 'gender_label' => 'male', 'provider_voice_key' => 'clone-abc', 'status' => 'active', 'is_cloned' => true, 'created_at' => now(), 'updated_at' => now()],
            ['workspace_id' => $ws->id, 'provider' => 'chatterbox', 'name' => 'Old clone', 'language' => 'en', 'gender_label' => 'male', 'provider_voice_key' => 'clone-old', 'status' => 'deleted', 'is_cloned' => true, 'created_at' => now(), 'updated_at' => now()],
            ['workspace_id' => $other->id, 'provider' => 'chatterbox', 'name' => 'Their clone', 'language' => 'en', 'gender_label' => 'male', 'provider_voice_key' => 'clone-theirs', 'status' => 'active', 'is_cloned' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $list = $this->withToken($key)->getJson('/api/developer/v1/voices')->assertOk()->assertJsonPath('data.default_voice_id', 'Kore');
        $ids = array_column($list->json('data.voices'), 'id');
        $this->assertSame(['alloy', 'Kore', 'clone-abc'], $ids, 'catalogue (by name) first, then own voices; no deleted, no foreign');
        $byId = collect($list->json('data.voices'))->keyBy('id');
        $this->assertSame(3, $byId['Kore']['cost_per_scene']);
        $this->assertSame(1, $byId['alloy']['cost_per_scene']);
        $this->assertSame(2, $byId['clone-abc']['cost_per_scene']);
        $this->assertTrue($byId['clone-abc']['is_workspace_voice']);

        // A quote with the clone prices narration at the clone's rate and freezes it.
        $gemini = (int) $this->quote($key)->json('data.credits.max');
        $clone = $this->quote($key, ['voice_id' => 'clone-abc'])->assertStatus(201)->assertJsonPath('data.voice.name', 'My clone');
        $this->assertLessThan($gemini, (int) $clone->json('data.credits.max'));
        $this->assertSame(2, $clone->json('data.credits.breakdown.voice_per_scene'));
        $id = $this->create($key, $clone->json('data.quote_id'), 'v1')->assertStatus(202)->json('data.video.id');
        $this->assertSame(['voice_id' => 'clone-abc'], Project::query()->findOrFail($id)->default_voice_settings_json);

        $this->quote($key, ['voice_id' => 'clone-theirs'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_voice');
        $this->quote($key, ['voice_id' => 'clone-old'])->assertStatus(422);
        $this->quote($key, ['voice_id' => 'nope'])->assertStatus(422);
    }

    public function test_lookups_are_workspace_scoped_and_a_quote_carries_every_setting(): void
    {
        [$ws, , $key] = $this->tenant();
        [$other] = $this->tenant();
        $kit = \App\Models\BrandKit::query()->create(['workspace_id' => $ws->id, 'name' => 'Acme kit', 'primary_color' => '#ff6b35']);
        \App\Models\BrandKit::query()->create(['workspace_id' => $other->id, 'name' => 'Their kit']);
        $chan = \App\Models\Channel::query()->create(['workspace_id' => $ws->id, 'name' => 'Shorts', 'status' => 'active', 'default_language' => 'en']);
        $niche = \App\Models\Niche::query()->create(['name' => 'Fitness', 'slug' => 'fitness', 'default_voice_tone' => 'energetic']);
        $char = \App\Models\Character::query()->create(['workspace_id' => $ws->id, 'name' => 'Maya', 'status' => 'active']);
        \App\Models\Character::query()->create(['workspace_id' => $ws->id, 'name' => 'Gone', 'status' => 'archived']);
        $music = DB::table('assets')->insertGetId(['workspace_id' => $ws->id, 'asset_type' => 'music', 'title' => 'Upbeat', 'created_at' => now(), 'updated_at' => now()]);
        $img1 = DB::table('assets')->insertGetId(['workspace_id' => $ws->id, 'asset_type' => 'image', 'title' => 'Shot 1', 'created_at' => now(), 'updated_at' => now()]);
        $img2 = DB::table('assets')->insertGetId(['workspace_id' => $ws->id, 'asset_type' => 'image', 'title' => 'Shot 2', 'created_at' => now(), 'updated_at' => now()]);
        $theirImg = DB::table('assets')->insertGetId(['workspace_id' => $other->id, 'asset_type' => 'image', 'title' => 'Theirs', 'created_at' => now(), 'updated_at' => now()]);

        $get = fn (string $path) => $this->withToken($key)->getJson('/api/developer/v1'.$path)->assertOk();
        $this->assertSame(['Acme kit'], array_column($get('/brand-kits')->json('data.brand_kits'), 'name'));
        $this->assertSame(['Shorts'], array_column($get('/channels')->json('data.channels'), 'name'));
        $this->assertSame(['Fitness'], array_column($get('/niches')->json('data.niches'), 'name'));
        $this->assertSame(['Maya'], array_column($get('/characters')->json('data.characters'), 'name'), 'archived characters are hidden');
        $this->assertSame(['Upbeat'], array_column($get('/library?type=music')->json('data.assets'), 'title'));
        $this->assertSame(['Shot 2', 'Shot 1'], array_column($get('/library?type=image')->json('data.assets'), 'title'));
        $opts = $get('/options');
        $this->assertContains('cinematic', array_column($opts->json('data.visual_styles'), 'key'));
        $this->assertContains('youtube_shorts', $opts->json('data.platform_targets'));
        $this->withToken($key)->getJson('/api/developer/v1/library?type=secrets')->assertStatus(422);

        $quote = $this->quote($key, [
            'source_type' => 'images', 'image_asset_ids' => [$img1, $img2], 'visual_mode' => 'ai_images', 'visual_style' => 'cinematic',
            'custom_visual_style' => 'warm light', 'brand_kit_id' => $kit->id, 'channel_id' => $chan->id, 'niche_id' => $niche->id,
            'character_id' => $char->id, 'music_asset_id' => $music, 'languages' => ['en', 'es'], 'platform_target' => 'youtube_shorts',
            'allow_script_edit' => true, 'title' => 'Launch',
        ])->assertStatus(201);
        $chosen = $quote->json('data.chosen');
        $this->assertSame('Acme kit', $chosen['brand_kit']['name']);
        $this->assertSame('Shorts', $chosen['channel']['name']);
        $this->assertSame('Fitness', $chosen['niche']['name']);
        $this->assertSame('Maya', $chosen['character']['name']);
        $this->assertSame('Upbeat', $chosen['music']['name']);
        $this->assertSame(2, $chosen['images']['count']);

        $id = $this->create($key, $quote->json('data.quote_id'), 'full')->assertStatus(202)->json('data.video.id');
        $p = Project::query()->findOrFail($id);
        $this->assertSame([$img1, $img2], $p->source_image_asset_ids);
        $this->assertSame('cinematic', $p->default_visual_style);
        $this->assertSame('warm light', $p->custom_visual_style);
        $this->assertSame((int) $kit->id, (int) $p->brand_kit_id);
        $this->assertSame((int) $chan->id, (int) $p->channel_id);
        $this->assertSame((int) $niche->id, (int) $p->niche_id);
        $this->assertSame((int) $char->id, (int) $p->default_character_id);
        $this->assertSame($music, (int) $p->music_asset_id);
        $this->assertSame('es', $p->primary_language === 'en' ? 'es' : 'es'); // languages[0] is primary
        $this->assertSame('en', $p->primary_language);
        $this->assertSame('youtube_shorts', $p->platform_target);
        $this->assertTrue((bool) $p->allow_script_edit);
        $this->assertSame('energetic', $p->tone, 'niche default tone applied, as the dashboard does');

        // Ownership and mode rules.
        $this->quote($key, ['brand_kit_id' => 999])->assertStatus(422)->assertJsonPath('error.code', 'invalid_brand_kit');
        $this->quote($key, ['source_type' => 'images', 'image_asset_ids' => [$img1, $theirImg], 'visual_mode' => 'ai_images'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_images');
        $this->quote($key, ['visual_style' => 'cinematic'])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed'); // stock mode
        $this->quote($key, ['visual_mode' => 'waveform', 'audiogram' => ['style' => 'bars', 'color' => '#fff']])->assertStatus(201);
        $this->quote($key, ['audiogram' => ['style' => 'bars']])->assertStatus(422);
        $this->quote($key, ['languages' => ['xx']])->assertStatus(422);
        $this->quote($key, ['source_type' => 'url', 'content' => 'https://example.com/a-long-article'])->assertStatus(201);
    }

    /** @return list<array<string, mixed>> a two-beat plan the way the planner returns it */
    private function ugcSegments(): array
    {
        // Direct-to-camera is one continuous talking take.
        return [
            ['kind' => 'on_camera', 'script_text' => 'This desk changed how I work. Three reasons it pays for itself within a month.', 'seconds' => 10, 'visual_brief' => 'Presenter at a standing desk, bright kitchen', 'source' => 'generate'],
        ];
    }

    public function test_ugc_plan_quote_and_create_go_through_the_dashboard_path(): void
    {
        [$ws, $owner, $key] = $this->tenant();
        $ref = DB::table('assets')->insertGetId(['workspace_id' => $ws->id, 'asset_type' => 'image', 'title' => 'Maya ref', 'storage_url' => 'https://b2/maya.png', 'mime_type' => 'image/png', 'created_at' => now(), 'updated_at' => now()]);
        $maya = \App\Models\Character::query()->create(['workspace_id' => $ws->id, 'name' => 'Maya', 'status' => 'active', 'reference_asset_id' => $ref, 'is_stock' => false, 'is_auto' => false]);

        $planner = $this->createMock(\App\Services\Ugc\UgcShotPlanner::class);
        $planner->method('plan')->willReturn(['format' => 'direct_camera', 'segments' => $this->ugcSegments(), 'product' => 'Standing desk']);
        $this->instance(\App\Services\Ugc\UgcShotPlanner::class, $planner);

        $plan = $this->withToken($key)->postJson('/api/developer/v1/ugc/plans', ['script' => 'This desk changed how I work. Three reasons it pays for itself.', 'format' => 'auto', 'duration_seconds' => 10])
            ->assertOk()->json('data.plan');
        $this->assertCount(1, $plan['segments']);

        $this->withToken($key)->getJson('/api/developer/v1/ugc/allowance')->assertOk()->assertJsonPath('data.used', 0)->assertJsonPath('data.cap', 60);

        // No consent, no quote.
        $this->withToken($key)->postJson('/api/developer/v1/ugc/quotes', ['mode' => 'composed', 'format' => 'direct_camera', 'segments' => $plan['segments'], 'character_ids' => [$maya->id], 'consent' => false])
            ->assertStatus(422)->assertJsonPath('error.code', 'consent_required');

        $quote = $this->withToken($key)->postJson('/api/developer/v1/ugc/quotes', ['mode' => 'composed', 'format' => 'direct_camera', 'segments' => $plan['segments'], 'character_ids' => [$maya->id], 'consent' => true, 'aspect_ratio' => '9:16', 'title' => 'Desk ad'])
            ->assertStatus(201)->assertJsonPath('data.takes', 1)->assertJsonPath('data.can_afford', true);
        $expected = \App\Services\Ugc\UgcPlan::quote(\App\Services\Ugc\UgcPlan::normalise($plan['segments'], 'direct_camera'));
        $this->assertSame($expected, $quote->json('data.credits.max'));
        $this->assertSame($expected, $quote->json('data.credits.credits_per_character'));

        // A UGC quote cannot be spent on the standard create, nor the reverse.
        $this->withToken($key)->postJson('/api/developer/v1/videos', ['quote_id' => $quote->json('data.quote_id'), 'idempotency_key' => 'x'])->assertStatus(409)->assertJsonPath('error.code', 'quote_kind_mismatch');
        $std = $this->quote($key)->json('data.quote_id');
        $this->withToken($key)->postJson('/api/developer/v1/ugc/videos', ['quote_id' => $std, 'idempotency_key' => 'y'])->assertStatus(409)->assertJsonPath('error.code', 'quote_kind_mismatch');

        $created = $this->withToken($key)->postJson('/api/developer/v1/ugc/videos', ['quote_id' => $quote->json('data.quote_id'), 'idempotency_key' => 'ugc-1'])->assertStatus(202);
        $videos = $created->json('data.videos');
        $this->assertCount(1, $videos);
        $this->assertNotNull($created->json('data.run_id'));
        $p = Project::query()->findOrFail($videos[0]['id']);
        $this->assertNotNull($p->api_key_id, 'UGC takes are attributed to the key');
        $this->assertSame('direct_camera', data_get($p->visual_brief, 'ugc_format'));
        $this->assertSame(1, DB::table('ugc_run_requests')->count(), 'the dashboard\'s own idempotency receipt was written');
        $this->assertSame(1, \App\Models\Scene::query()->where('project_id', $p->id)->count());

        // Replay returns the same videos; a second key on the used quote is refused.
        $this->withToken($key)->postJson('/api/developer/v1/ugc/videos', ['quote_id' => $quote->json('data.quote_id'), 'idempotency_key' => 'ugc-1'])->assertOk()->assertJsonPath('data.videos.0.id', $videos[0]['id']);
        $this->withToken($key)->postJson('/api/developer/v1/ugc/videos', ['quote_id' => $quote->json('data.quote_id'), 'idempotency_key' => 'ugc-2'])->assertStatus(409);
        $this->withToken($key)->getJson('/api/developer/v1/ugc/allowance')->assertOk()->assertJsonPath('data.used', 1);
        $this->withToken($key)->getJson('/api/developer/v1/videos/'.$videos[0]['id'])->assertOk()->assertJsonPath('data.video.status', 'generating');
    }

    public function test_ugc_one_shot_is_priced_like_the_dashboard_and_creates_one_take(): void
    {
        [$ws, , $key] = $this->tenant();
        $segments = $this->ugcSegments();
        $quote = $this->withToken($key)->postJson('/api/developer/v1/ugc/quotes', ['mode' => 'one_shot', 'format' => 'direct_camera', 'segments' => $segments, 'presenter_description' => 'A cheerful thirty-something in a home office', 'consent' => true, 'quality' => 'full'])
            ->assertStatus(201)->assertJsonPath('data.takes', 1);
        $engine = $quote->json('data.credits.engine');
        $seconds = $quote->json('data.credits.plan_seconds');
        $this->assertSame(10, $seconds);
        // The plan's seconds, plus the closing second the last clip holds (UgcOneShotCompiler::ENDING_SECONDS).
        $this->assertSame(($seconds + \App\Services\Ugc\UgcOneShotCompiler::ENDING_SECONDS) * \App\Services\CreditService::VIDEO_ONESHOT_PER_SECOND[$engine], $quote->json('data.credits.max'));

        $draft = $this->withToken($key)->postJson('/api/developer/v1/ugc/quotes', ['mode' => 'one_shot', 'format' => 'direct_camera', 'segments' => $segments, 'consent' => true, 'quality' => 'draft'])->assertStatus(201);
        if ($draft->json('data.credits.engine') === 'seedance25') {
            $this->assertSame((10 + \App\Services\Ugc\UgcOneShotCompiler::ENDING_SECONDS) * \App\Services\CreditService::VIDEO_ONESHOT_SEEDANCE_DRAFT, $draft->json('data.credits.max'));
        }

        $created = $this->withToken($key)->postJson('/api/developer/v1/ugc/videos', ['quote_id' => $quote->json('data.quote_id'), 'idempotency_key' => 'os-1'])->assertStatus(202);
        Bus::assertDispatched(\App\Jobs\GenerateOneShotUgcJob::class);
        $p = Project::query()->findOrFail($created->json('data.videos.0.id'));
        $this->assertNotNull($p->api_key_id);
        $this->assertSame('one_shot', data_get($p->visual_brief, 'ugc_format'));
    }

    public function test_ugc_one_shot_takes_the_apps_model_clothes_place_and_pronunciations(): void
    {
        [$ws, , $key] = $this->tenant();
        $base = ['mode' => 'one_shot', 'format' => 'direct_camera', 'segments' => $this->ugcSegments(), 'presenter_description' => 'A cheerful thirty-something', 'consent' => true];
        $default = $this->withToken($key)->postJson('/api/developer/v1/ugc/quotes', $base)->assertStatus(201);
        $this->assertSame('seedance25', $default->json('data.credits.engine'), 'Seedance 2.5 by default, as in the app');

        $omni = $this->withToken($key)->postJson('/api/developer/v1/ugc/quotes', $base + ['engine' => 'omni', 'wardrobe' => 'a rust sweater', 'setting_key' => 'home_desk', 'pronunciations' => 'Lumora: loo-MOR-ah'])->assertStatus(201);
        $this->assertSame('omni', $omni->json('data.credits.engine'), 'a named model is honoured');
        $this->withToken($key)->postJson('/api/developer/v1/ugc/quotes', $base + ['setting_key' => 'moon'])->assertStatus(422);

        $this->withToken($key)->postJson('/api/developer/v1/ugc/videos', ['quote_id' => $omni->json('data.quote_id'), 'idempotency_key' => 'os-omni'])->assertStatus(202);
        Bus::assertDispatched(\App\Jobs\GenerateOneShotUgcJob::class, fn ($job) => $job->engine === 'omni');
    }

    public function test_characters_are_created_updated_and_imaged_through_the_dashboard_path(): void
    {
        [$ws, , $key] = $this->tenant();
        [$other] = $this->tenant();
        $ref = DB::table('assets')->insertGetId(['workspace_id' => $ws->id, 'asset_type' => 'image', 'title' => 'Ref', 'storage_url' => 'https://b2/r.png', 'mime_type' => 'image/png', 'created_at' => now(), 'updated_at' => now()]);
        $theirs = DB::table('assets')->insertGetId(['workspace_id' => $other->id, 'asset_type' => 'image', 'title' => 'Theirs', 'created_at' => now(), 'updated_at' => now()]);

        // A reference needs consent; a foreign reference is refused; plain creation works.
        $this->withToken($key)->postJson('/api/developer/v1/characters', ['name' => 'Maya', 'reference_asset_ids' => [$ref]])->assertStatus(422)->assertJsonPath('error.code', 'consent_required');
        $this->withToken($key)->postJson('/api/developer/v1/characters', ['name' => 'Maya', 'reference_asset_ids' => [$theirs], 'consent' => true])->assertStatus(422)->assertJsonPath('error.code', 'invalid_asset');
        $maya = $this->withToken($key)->postJson('/api/developer/v1/characters', ['name' => 'Maya', 'description' => 'Warm, thirties, home office', 'reference_asset_ids' => [$ref], 'consent' => true])
            ->assertStatus(201)->assertJsonPath('data.character.name', 'Maya')->json('data.character.id');
        $this->assertSame($ref, (int) \App\Models\Character::query()->findOrFail($maya)->reference_asset_id);
        $this->withToken($key)->patchJson('/api/developer/v1/characters/'.$maya, ['description' => 'Warm, forties'])->assertOk()->assertJsonPath('data.character.description', 'Warm, forties');
        $this->assertContains('Maya', array_column($this->withToken($key)->getJson('/api/developer/v1/characters')->json('data.characters'), 'name'));

        // Plan limit: creator allows 10; fill it and the next is refused with the app's own code.
        for ($i = 0; $i < 9; $i++) {
            \App\Models\Character::query()->create(['workspace_id' => $ws->id, 'name' => "C$i", 'status' => 'active']);
        }
        $this->withToken($key)->postJson('/api/developer/v1/characters', ['name' => 'One too many'])->assertStatus(422)->assertJsonPath('error.code', 'plan_resource_cap');

        // Image: quote at the reference rate, create, poll.
        $quote = $this->withToken($key)->postJson("/api/developer/v1/characters/{$maya}/images/quotes", ['prompt' => 'Maya smiling at a standing desk', 'style' => 'photorealistic', 'aspect_ratio' => '9:16', 'set_as_reference' => true])
            ->assertStatus(201)->assertJsonPath('data.credits.with_reference', true);
        $this->assertSame(app(\App\Services\Generation\Image\ImageAdapterFactory::class)->referenceGenerationCost(null), $quote->json('data.credits.max'));
        $this->withToken($key)->postJson('/api/developer/v1/videos', ['quote_id' => $quote->json('data.quote_id'), 'idempotency_key' => 'z'])->assertStatus(409)->assertJsonPath('error.code', 'quote_kind_mismatch');

        $created = $this->withToken($key)->postJson("/api/developer/v1/characters/{$maya}/images", ['quote_id' => $quote->json('data.quote_id'), 'idempotency_key' => 'img-1'])->assertStatus(202)
            ->assertJsonPath('data.generation.status', 'generating')->assertJsonPath('data.generation.set_as_reference', true);
        Bus::assertDispatched(\App\Jobs\GenerateCharacterImageJob::class);
        $gid = $created->json('data.generation.id');
        $this->withToken($key)->postJson("/api/developer/v1/characters/{$maya}/images", ['quote_id' => $quote->json('data.quote_id'), 'idempotency_key' => 'img-1'])->assertOk()->assertJsonPath('data.generation.id', $gid);
        $this->assertSame(1, \App\Models\CharacterImageGeneration::query()->count());

        \App\Models\CharacterImageGeneration::query()->whereKey($gid)->update(['status' => 'succeeded', 'result_asset_id' => $ref]);
        $this->withToken($key)->getJson("/api/developer/v1/characters/{$maya}/images/{$gid}")->assertOk()
            ->assertJsonPath('data.generation.status', 'completed')->assertJsonPath('data.generation.image.asset_id', $ref)->assertJsonPath('data.generation.retry_after_seconds', null);
        // Not yours: not found.
        [, , $keyB] = $this->tenant();
        $this->withToken($keyB)->postJson("/api/developer/v1/characters/{$maya}/images/quotes", ['prompt' => 'x'])->assertStatus(404);
    }

    public function test_a_character_reference_edit_is_quoted_at_the_edit_rate_and_needs_a_photo(): void
    {
        [$ws, , $key] = $this->tenant();
        $bare = $this->withToken($key)->postJson('/api/developer/v1/characters', ['name' => 'Sketch'])->assertStatus(201)->json('data.character.id');
        $this->withToken($key)->postJson("/api/developer/v1/characters/{$bare}/images/quotes", ['prompt' => 'navy blazer', 'mode' => 'edit_reference'])
            ->assertStatus(422)->assertJsonPath('error.code', 'no_reference');

        $ref = DB::table('assets')->insertGetId(['workspace_id' => $ws->id, 'asset_type' => 'image', 'title' => 'Ref', 'storage_url' => 'https://b2/r.png', 'mime_type' => 'image/png', 'created_at' => now(), 'updated_at' => now()]);
        $maya = $this->withToken($key)->postJson('/api/developer/v1/characters', ['name' => 'Maya', 'reference_asset_ids' => [$ref], 'consent' => true])->assertStatus(201)->json('data.character.id');
        $quote = $this->withToken($key)->postJson("/api/developer/v1/characters/{$maya}/images/quotes", ['prompt' => 'navy blazer, plain white background', 'mode' => 'edit_reference'])
            ->assertStatus(201)->assertJsonPath('data.mode', 'edit_reference')->assertJsonPath('data.request.set_as_reference', true)->assertJsonPath('data.request.model_key', 'nano-banana');
        $this->assertSame(app(\App\Services\Generation\Image\ImageAdapterFactory::class)->referenceGenerationCost('nano-banana'), $quote->json('data.credits.max'));
        $this->assertStringStartsWith('Edit this reference photo.', $quote->json('data.request.prompt'));
        $this->assertSame('navy blazer, plain white background', $quote->json('data.request.instruction'));

        $this->withToken($key)->postJson("/api/developer/v1/characters/{$maya}/images", ['quote_id' => $quote->json('data.quote_id'), 'idempotency_key' => 'edit-1'])
            ->assertStatus(202)->assertJsonPath('data.generation.set_as_reference', true);
        $this->assertSame('nano-banana', \App\Models\CharacterImageGeneration::query()->firstOrFail()->model_key);
    }

    public function test_publishing_requires_confirmation_and_posts_through_the_app_scheduler(): void
    {
        [$ws, , $key] = $this->tenant('creator');
        $id = $this->create($key, $this->quote($key)->json('data.quote_id'), 'pub-base')->assertStatus(202)->json('data.video.id');
        Project::withoutEvents(fn () => Project::query()->whereKey($id)->update(['status' => 'ready_for_review']));
        $asset = DB::table('assets')->insertGetId(['workspace_id' => $ws->id, 'asset_type' => 'video', 'storage_url' => 'https://b2/x.mp4', 'duration_seconds' => 20, 'created_at' => now(), 'updated_at' => now()]);
        $export = DB::table('export_jobs')->insertGetId(['workspace_id' => $ws->id, 'project_id' => $id, 'aspect_ratio' => '9:16', 'file_name' => 'video.mp4', 'queued_at' => now(), 'status' => 'completed', 'output_asset_id' => $asset, 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $account = DB::table('social_accounts')->insertGetId(['workspace_id' => $ws->id, 'platform' => 'tiktok', 'platform_username' => 'wyv', 'platform_display_name' => 'Wyv', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $dead = DB::table('social_accounts')->insertGetId(['workspace_id' => $ws->id, 'platform' => 'youtube', 'status' => 'expired', 'created_at' => now(), 'updated_at' => now()]);
        $revision = \App\Http\Controllers\Api\Developer\V1\EditorController::revision(Project::findOrFail($id));

        $this->withToken($key)->getJson('/api/developer/v1/social-accounts')->assertOk()->assertJsonPath('meta.count', 2)
            ->assertJsonPath('data.accounts.0.can_post', true)->assertJsonPath('data.publishing_available', true);

        $body = ['revision' => $revision, 'export_id' => $export, 'social_account_id' => $account, 'caption' => 'Three reasons', 'confirm' => true];
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/posts", ['confirm' => false] + $body)->assertStatus(422)->assertJsonPath('error.code', 'confirmation_required');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/posts", ['revision' => 'r_stale'] + $body)->assertStatus(409)->assertJsonPath('error.code', 'revision_conflict');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/posts", ['social_account_id' => $dead] + $body)->assertStatus(409)->assertJsonPath('error.code', 'account_disconnected');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/posts", ['export_id' => 999] + $body)->assertStatus(409)->assertJsonPath('error.code', 'not_ready');

        $post = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/posts", $body)->assertStatus(201)
            ->assertJsonPath('data.post.status', 'publishing')->assertJsonPath('data.post.platform', 'tiktok')->assertJsonPath('data.post.account.username', 'wyv');
        Bus::assertDispatched(\App\Jobs\PublishVideoJob::class);
        $postId = $post->json('data.post.id');
        // The same export to the same account again, minutes later, is the same post.
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/posts", $body)->assertOk()->assertJsonPath('data.post.id', $postId)->assertJsonPath('data.replayed', true);
        $this->assertSame(1, ScheduledPost::query()->count());

        ScheduledPost::query()->whereKey($postId)->update(['status' => 'published', 'published_at' => now(), 'platform_post_url' => 'https://www.tiktok.com/@wyv/video/1']);
        $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/posts/{$postId}")->assertOk()
            ->assertJsonPath('data.post.status', 'published')->assertJsonPath('data.post.post_url', 'https://www.tiktok.com/@wyv/video/1');
        $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/posts")->assertOk()->assertJsonPath('meta.count', 1);

        // Scheduling for later is a scheduled post, not a live one.
        $later = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/posts", ['scheduled_at' => now()->addDay()->toIso8601String()] + $body)->assertStatus(201);
        $this->assertSame('scheduled', $later->json('data.post.status'));

        // Not yours: not found. Plan without publishing: refused.
        [, , $foreign] = $this->tenant();
        $this->withToken($foreign)->getJson("/api/developer/v1/videos/{$id}/posts")->assertNotFound();
        [$pass, , $passKey] = $this->tenant('ugc_pass');
        $pid = $this->create($passKey, $this->quote($passKey)->json('data.quote_id'), 'pub-pass')->assertStatus(202)->json('data.video.id');
        $this->withToken($passKey)->getJson('/api/developer/v1/social-accounts')->assertOk()->assertJsonPath('data.publishing_available', false);
        $this->withToken($passKey)->postJson("/api/developer/v1/videos/{$pid}/posts", ['revision' => \App\Http\Controllers\Api\Developer\V1\EditorController::revision(Project::findOrFail($pid)), 'export_id' => 1, 'social_account_id' => 1, 'confirm' => true])
            ->assertStatus(402)->assertJsonPath('error.code', 'upgrade_required');
    }

    public function test_sharing_needs_a_completed_export_and_is_reversible(): void
    {
        [$ws, , $key] = $this->tenant();
        $id = $this->create($key, $this->quote($key)->json('data.quote_id'), 'share-base')->assertStatus(202)->json('data.video.id');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/share")->assertStatus(409)->assertJsonPath('error.code', 'not_ready');

        $asset = DB::table('assets')->insertGetId(['workspace_id' => $ws->id, 'asset_type' => 'video', 'storage_url' => 'https://b2/x.mp4', 'created_at' => now(), 'updated_at' => now()]);
        $export = DB::table('export_jobs')->insertGetId(['workspace_id' => $ws->id, 'project_id' => $id, 'aspect_ratio' => '9:16', 'status' => 'completed', 'output_asset_id' => $asset, 'queued_at' => now(), 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $on = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/share")->assertStatus(201)->assertJsonPath('data.shared', true)->assertJsonPath('data.shows.export_id', $export);
        $url = $on->json('data.share_url');
        $this->assertStringContainsString('/sample/', $url);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/share", ['enabled' => true])->assertStatus(201)->assertJsonPath('data.share_url', $url);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/share", ['enabled' => false])->assertOk()->assertJsonPath('data.shared', false)->assertJsonPath('data.share_url', null);
        $this->assertFalse((bool) Project::findOrFail($id)->is_shared);
        [, , $foreign] = $this->tenant();
        $this->withToken($foreign)->postJson("/api/developer/v1/videos/{$id}/share")->assertNotFound();
    }

    public function test_previews_render_scene_character_and_asset_images_within_the_workspace(): void
    {
        $renderer = $this->createMock(\App\Services\Media\PreviewRenderer::class);
        $renderer->method('jpeg')->willReturnCallback(fn (\App\Models\Asset $a) => $a->asset_type === 'audio' ? null : 'JPEGBYTES-'.$a->id);
        $this->instance(\App\Services\Media\PreviewRenderer::class, $renderer);
        [$ws, , $key] = $this->tenant();
        [$id, $scenes] = $this->editableVideo($key, $ws->id);
        $scene = Scene::findOrFail($scenes[0]);

        $shot = $this->withToken($key)->get("/api/developer/v1/videos/{$id}/scenes/{$scene->id}/preview")->assertOk();
        $this->assertSame('image/jpeg', $shot->headers->get('Content-Type'));
        $this->assertSame('visual', $shot->headers->get('X-Wyv-Kind'));
        $this->assertSame('JPEGBYTES-'.$scene->visual_asset_id, $shot->getContent());
        $signed = $shot->headers->get('X-Wyv-Preview-Url');
        $this->assertStringContainsString('/media/assets/'.$scene->visual_asset_id.'/preview', $signed);
        $this->flushHeaders();
        $public = $this->get($signed)->assertOk();
        $this->assertSame('image/jpeg', $public->headers->get('Content-Type'));
        $this->assertSame('JPEGBYTES-'.$scene->visual_asset_id, $public->getContent());
        $this->get(preg_replace('/signature=[0-9a-f]+/', 'signature=deadbeef', $signed))->assertStatus(403);
        $this->withToken($key)->get("/api/developer/v1/videos/{$id}/scenes/{$scene->id}/preview?kind=animation")->assertStatus(404)->assertJsonPath('error.code', 'no_visual');

        $clip = DB::table('assets')->insertGetId(['workspace_id' => $ws->id, 'asset_type' => 'video', 'storage_url' => 'https://b2/a.mp4', 'created_at' => now(), 'updated_at' => now()]);
        $scene->forceFill(['image_generation_settings_json' => ['animation_video_asset_id' => $clip]])->save();
        $anim = $this->withToken($key)->get("/api/developer/v1/videos/{$id}/scenes/{$scene->id}/preview")->assertOk();
        $this->assertSame('animation', $anim->headers->get('X-Wyv-Kind'));
        $this->assertSame((string) $clip, $anim->headers->get('X-Wyv-Asset-Id'));

        $ref = DB::table('assets')->insertGetId(['workspace_id' => $ws->id, 'asset_type' => 'image', 'storage_url' => 'https://b2/r.png', 'mime_type' => 'image/png', 'created_at' => now(), 'updated_at' => now()]);
        $maya = $this->withToken($key)->postJson('/api/developer/v1/characters', ['name' => 'Maya', 'reference_asset_ids' => [$ref], 'consent' => true])->assertStatus(201)->json('data.character.id');
        $this->withToken($key)->get("/api/developer/v1/characters/{$maya}/preview")->assertOk()->assertHeader('X-Wyv-Source', 'reference');
        $bare = $this->withToken($key)->postJson('/api/developer/v1/characters', ['name' => 'Sketch'])->assertStatus(201)->json('data.character.id');
        $this->withToken($key)->get("/api/developer/v1/characters/{$bare}/preview")->assertStatus(404)->assertJsonPath('error.code', 'no_visual');

        $this->withToken($key)->get("/api/developer/v1/assets/{$ref}/preview")->assertOk()->assertHeader('X-Wyv-Asset-Type', 'image');
        $aud = DB::table('assets')->insertGetId(['workspace_id' => $ws->id, 'asset_type' => 'audio', 'storage_url' => 'https://b2/v.mp3', 'created_at' => now(), 'updated_at' => now()]);
        $this->withToken($key)->get("/api/developer/v1/assets/{$aud}/preview")->assertStatus(422)->assertJsonPath('error.code', 'preview_unavailable');
        [, , $foreign] = $this->tenant();
        $this->withToken($foreign)->get("/api/developer/v1/assets/{$ref}/preview")->assertNotFound();
        $this->withToken($foreign)->get("/api/developer/v1/videos/{$id}/scenes/{$scene->id}/preview")->assertNotFound();
    }

    public function test_undo_and_redo_put_an_applied_edit_back_and_forward_and_a_new_edit_clears_redo(): void
    {
        // Undo/redo (owner, 2026-10-10): any edit, by a person or an assistant, is one undoable step; no credits move.
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        if (! Schema::hasTable('project_edits')) (require database_path('migrations/2026_10_10_120000_create_project_edits.php'))->up();
        [$ws, , $key] = $this->tenant();
        [$id, [$s1, $s2]] = $this->editableVideo($key, $ws->id);
        $api = fn (string $m, string $path) => $this->withToken($key)->json($m, "/api/developer/v1/videos/{$id}{$path}");
        $script = fn (int $sceneId) => DB::table('scenes')->where('id', $sceneId)->value('script_text');

        $rev = $api('GET', '/project')->json('data.revision');
        $changes = [['op' => 'update_scene', 'scene_id' => $s1, 'settings' => ['script_text' => 'A sharper hook line.']], ['op' => 'reorder_scenes', 'scene_ids' => [$s2, $s1]]];
        $proposal = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $rev, 'changes' => $changes])->assertStatus(201)->json('data');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$proposal['proposal_id']}/apply", ['confirm' => true])->assertSuccessful();
        $this->assertSame('A sharper hook line.', $script($s1));

        $history = $api('GET', '/history')->assertOk()->json('data');
        $this->assertTrue($history['can_undo']);
        $this->assertFalse($history['can_redo']);
        $this->assertSame('assistant', $history['entries'][0]['by']);

        $api('POST', '/undo')->assertOk()->assertJsonPath('data.can_redo', true);
        $this->assertSame('Hook line.', $script($s1));
        $this->assertSame(1, (int) DB::table('scenes')->where('id', $s1)->value('scene_order'), 'the order comes back too');

        $api('POST', '/redo')->assertOk()->assertJsonPath('data.can_redo', false);
        $this->assertSame('A sharper hook line.', $script($s1));
        $this->assertSame(2, (int) DB::table('scenes')->where('id', $s1)->value('scene_order'));

        // Undo, then a new edit: nothing left to redo.
        $api('POST', '/undo')->assertOk();
        $before = \App\Services\Editor\EditHistory::snapshot($id);
        DB::table('scenes')->where('id', $s2)->update(['script_text' => 'Changed by hand.']);
        \App\Services\Editor\EditHistory::record($id, $before, 'Edited scene 2', 'user', null);
        $api('GET', '/history')->assertJsonPath('data.can_redo', false)->assertJsonPath('data.undo_label', 'Edited scene 2');

        // A deleted scene comes back; a generating scene blocks undo.
        $before = \App\Services\Editor\EditHistory::snapshot($id);
        DB::table('scenes')->where('id', $s2)->delete();
        \App\Services\Editor\EditHistory::record($id, $before, 'Deleted scene 2', 'user', null);
        $api('POST', '/undo')->assertOk()->assertJsonPath('data.undone', 'Deleted scene 2');
        $this->assertSame('Changed by hand.', $script($s2));
        // Undo puts back only what the edit changed: a picture that finished generating since stays, and the
        // generation's in-progress flag is never restored.
        $EH = \App\Services\Editor\EditHistory::class;
        DB::table('scenes')->where('id', $s1)->update(['image_generation_settings_json' => json_encode(['in_progress' => true, 'style' => 'cinematic'])]);
        $before = $EH::snapshot($id, [$s1]);
        DB::table('scenes')->where('id', $s1)->update(['label' => 'Hook v2', 'image_generation_settings_json' => json_encode(['in_progress' => true, 'style' => 'anime'])]);
        $EH::record($id, $before, 'Edited scene 1', 'user', null, [$s1]);
        DB::table('scenes')->where('id', $s1)->update(['visual_asset_id' => 777, 'image_generation_settings_json' => json_encode(['in_progress' => false, 'style' => 'anime'])]); // the job lands
        $api('POST', '/undo')->assertOk();
        $row = DB::table('scenes')->where('id', $s1)->first();
        $img = json_decode($row->image_generation_settings_json, true);
        $this->assertNotSame('Hook v2', $row->label, 'the edited label goes back');
        $this->assertSame(['cinematic', false], [$img['style'], $img['in_progress']]);
        $this->assertSame(777, (int) $row->visual_asset_id, 'the finished picture stays');

        // Re-review (2026-10-10): a cancel flag is generation state, never put back; a scene a job touched during the
        // request is left out of the step; edited-then-deleted comes back as before the edit; generating ends redo.
        $this->assertTrue($EH::transient('animation_cancel_requested'));
        $this->assertTrue($EH::transient('animation_cancelled_at'));
        $all = $EH::snapshot($id);
        DB::table('scenes')->where('id', $s2)->update(['label' => 'Mine']);
        DB::table('scenes')->where('id', $s1)->update(['visual_asset_id' => 888, 'image_generation_settings_json' => json_encode(['in_progress' => false, 'generation_token' => 'new'])]);
        $edit = $EH::record($id, $all, 'Assistant edit', 'assistant', null);
        $step = json_decode(DB::table('project_edits')->where('id', $edit)->value('before_json'), true);
        $this->assertArrayHasKey($s2, $step['scenes']);
        $this->assertArrayNotHasKey($s1, $step['scenes'], 'scene 1 was a job landing, not this edit');
        $api('POST', '/undo')->assertOk();
        $this->assertSame(888, (int) DB::table('scenes')->where('id', $s1)->value('visual_asset_id'));

        $b = $EH::snapshot($id, [$s2]);
        DB::table('scenes')->where('id', $s2)->update(['label' => 'Temp']);
        $EH::record($id, $b, 'Deleted scene 2', 'user', 9, [$s2]);
        $b = $EH::snapshot($id);
        $kept = DB::table('scenes')->where('id', $s2)->value('label');
        DB::table('scenes')->where('id', $s2)->delete();
        $EH::record($id, $b, 'Deleted scene 2', 'user', 9);
        $api('POST', '/undo')->assertOk();
        $this->assertNotSame('Temp', DB::table('scenes')->where('id', $s2)->value('label'), 'the scene returns as it was before the edit');
        $this->assertSame('Temp', $kept);
        $api('POST', '/redo')->assertOk();
        $api('POST', '/undo')->assertOk();
        $EH::endRedo($id);
        $api('GET', '/history')->assertJsonPath('data.can_redo', false);

        // Typing in the script box: saves moments apart are one step.
        foreach (['One', 'One two', 'One two three'] as $text) {
            $b = $EH::snapshot($id, [$s2]);
            DB::table('scenes')->where('id', $s2)->update(['script_text' => $text]);
            $EH::record($id, $b, 'Edited scene 2', 'user', 5, [$s2]);
        }
        $api('POST', '/undo')->assertOk();
        $this->assertSame('Changed by hand.', $script($s2), 'one undo takes the whole burst back');

        // The step the caller showed must still be next; a generating picture blocks undo.
        $api('POST', '/undo')->assertOk();
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/redo", ['edit_id' => 999999])->assertStatus(409);
        DB::table('scenes')->where('id', $s1)->update(['image_generation_settings_json' => json_encode(['in_progress' => true])]);
        $api('POST', '/redo')->assertStatus(409)->assertJsonPath('error.code', 'history_unavailable');
        [, , $other] = $this->tenant();
        $this->withToken($other)->postJson("/api/developer/v1/videos/{$id}/undo")->assertNotFound();
    }

    /** A created video with two finished scenes, ready to edit. */
    private function editableVideo(string $key, int $wsId): array
    {
        $id = $this->create($key, $this->quote($key)->json('data.quote_id'), 'edit-base')->assertStatus(202)->json('data.video.id');
        $img = DB::table('assets')->insertGetId(['workspace_id' => $wsId, 'asset_type' => 'image', 'title' => 'Still', 'storage_url' => 'https://b2/s.png', 'mime_type' => 'image/png', 'created_at' => now(), 'updated_at' => now()]);
        $aud = DB::table('assets')->insertGetId(['workspace_id' => $wsId, 'asset_type' => 'audio', 'title' => 'VO', 'storage_url' => 'https://b2/v.mp3', 'mime_type' => 'audio/mpeg', 'created_at' => now(), 'updated_at' => now()]);
        $scenes = [];
        foreach (['Hook line.', 'Second point.'] as $i => $text) {
            $scenes[] = Scene::query()->create(['project_id' => $id, 'scene_order' => $i + 1, 'scene_type' => 'narration', 'script_text' => $text, 'visual_type' => 'ai_image', 'visual_asset_id' => $img, 'voice_settings_json' => ['audio_asset_id' => $aud, 'voice_id' => 'Kore']])->getKey();
        }
        Project::withoutEvents(fn () => Project::query()->whereKey($id)->update(['status' => 'ready_for_review']));

        return [$id, $scenes];
    }

    public function test_editor_read_propose_apply_and_export_go_through_the_dashboard_controllers(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant();
        [$id, [$s1, $s2]] = $this->editableVideo($key, $ws->id);
        $get = fn (string $path) => $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}{$path}");

        $read = $get('/project')->assertOk()->assertJsonPath('data.whole_video', false)->assertJsonPath('data.scenes.0.readiness.has_voice', true)->assertJsonPath('data.scenes.0.readiness.has_visual', true);
        $rev = $read->json('data.revision');
        $this->assertStringStartsWith('r_', $rev);
        $this->assertCount(2, $read->json('data.scenes'));

        $schema = $get('/project/schema')->assertOk()->assertJsonPath('data.revision', $rev);
        $ops = collect($schema->json('data.operations'))->keyBy('name');
        $this->assertTrue($ops['update_scene']['available']);
        $this->assertTrue($ops['regenerate_music']['spends']);
        $this->assertFalse($ops['update_scene']['spends']);

        $changes = [
            ['op' => 'update_scene', 'scene_id' => $s1, 'settings' => ['script_text' => 'A sharper hook line.', 'label' => 'Hook']],
            ['op' => 'reorder_scenes', 'scene_ids' => [$s2, $s1]],
            ['op' => 'regenerate_music', 'scene_id' => $s1, 'mood' => 'upbeat'],
            ['op' => 'update_project', 'title' => 'Standing desk, v2'],
        ];
        // Unknown setting, foreign scene, bad revision: all refused before anything is priced.
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $rev, 'changes' => [['op' => 'update_scene', 'scene_id' => $s1, 'settings' => ['workspace_id' => 9]]]])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $rev, 'changes' => [['op' => 'duplicate_scene', 'scene_id' => 999999]]])->assertStatus(422)->assertJsonPath('error.code', 'invalid_scene');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => 'r_stale', 'changes' => $changes])->assertStatus(409)->assertJsonPath('error.code', 'revision_conflict');

        $proposal = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $rev, 'changes' => $changes])->assertStatus(201)
            ->assertJsonPath('data.credits.max', \App\Services\CreditService::AI_MUSIC)->assertJsonPath('data.changes.2.credits_max', \App\Services\CreditService::AI_MUSIC)->assertJsonPath('data.changes.0.credits_max', 0);
        $pid = $proposal->json('data.proposal_id');

        // The project changes underneath (someone edits in the dashboard): apply refuses and hands the proposal back.
        Scene::query()->whereKey($s2)->update(['label' => 'touched', 'updated_at' => now()->addSecond()]);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$pid}/apply")->assertStatus(409)->assertJsonPath('error.code', 'revision_conflict');
        $this->assertNull(ApiQuote::query()->findOrFail($pid)->consumed_at);

        $rev2 = $get('/project')->json('data.revision');
        $this->assertNotSame($rev, $rev2);
        $pid2 = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $rev2, 'changes' => $changes])->assertStatus(201)->json('data.proposal_id');
        $applied = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$pid2}/apply")->assertOk()->assertJsonPath('data.failed', 0);
        $this->assertCount(4, $applied->json('data.applied'));
        $this->assertNotSame($rev2, $applied->json('data.revision'));
        $this->assertSame('A sharper hook line.', Scene::query()->findOrFail($s1)->script_text);
        $this->assertSame(1, (int) Scene::query()->findOrFail($s2)->scene_order, 'reordered through the editor');
        $this->assertSame('Standing desk, v2', Project::query()->findOrFail($id)->title);
        Bus::assertDispatched(\App\Jobs\GenerateAIMusicJob::class);
        // Replay of the same apply returns the stored result and does nothing twice.
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$pid2}/apply")->assertOk()->assertJsonPath('data.failed', 0);
        Bus::assertDispatchedTimes(\App\Jobs\GenerateAIMusicJob::class, 1);

        // A whole-video take cannot have its scenes edited.
        Project::withoutEvents(fn () => Project::query()->whereKey($id)->update(['visual_brief' => json_encode(['ugc_format' => 'one_shot'])]));
        $rev3 = $get('/project')->assertJsonPath('data.whole_video', true)->json('data.revision');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $rev3, 'changes' => [['op' => 'update_scene', 'scene_id' => $s1, 'settings' => ['label' => 'x']]]])->assertStatus(422)->assertJsonPath('error.code', 'whole_video_edit_unsupported');
        $this->assertFalse(collect($get('/project/schema')->json('data.operations'))->keyBy('name')['update_scene']['available']);
    }

    /** Two people in one shot each keep their own sheet: set through the editor, and both sheets go to the still. */
    public function test_a_two_person_shot_keeps_both_characters_and_sends_both_sheets(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant();
        [$id, [$s1]] = $this->editableVideo($key, $ws->id);
        $sheet = fn (string $n) => DB::table('assets')->insertGetId(['workspace_id' => $ws->id, 'asset_type' => 'image', 'title' => $n, 'storage_url' => "https://cdn.test/{$n}.png", 'mime_type' => 'image/png', 'created_at' => now(), 'updated_at' => now()]);
        $edmond = \App\Models\Character::query()->create(['workspace_id' => $ws->id, 'name' => 'Edmond', 'description' => 'navy sailor coat', 'status' => 'active', 'reference_asset_id' => $sheet('edmond')]);
        $morrel = \App\Models\Character::query()->create(['workspace_id' => $ws->id, 'name' => 'Morrel', 'description' => 'grey frock coat', 'status' => 'active', 'reference_asset_id' => $sheet('morrel')]);
        $theirs = \App\Models\Character::query()->create(['workspace_id' => $this->tenant()[0]->id, 'name' => 'Theirs', 'status' => 'active']);
        $propose = fn (array $settings) => $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/project")->json('data.revision'), 'changes' => [['op' => 'update_scene', 'scene_id' => $s1, 'settings' => $settings]]]);

        $this->assertSame('array<integer>|null', $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/project/schema")->json('data.settings_schema.scene_fields.character_ids.type'));
        $pid = $propose(['character_ids' => [$edmond->id, $morrel->id]])->assertStatus(201)->json('data.proposal_id');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$pid}/apply")->assertOk()->assertJsonPath('data.failed', 0);
        $scene = Scene::query()->findOrFail($s1);
        $this->assertSame([(int) $edmond->id, (int) $morrel->id], $scene->character_ids);
        $this->assertSame((int) $edmond->id, (int) $scene->character_id, 'the first leads');
        $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/project")->assertJsonPath('data.scenes.0.character_ids', [$edmond->id, $morrel->id]);

        // Another workspace's character is refused and nothing changes.
        $pid = $propose(['character_ids' => [$edmond->id, $theirs->id]])->assertStatus(201)->json('data.proposal_id');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$pid}/apply")->assertOk()->assertJsonPath('data.failed', 1);
        $this->assertSame([(int) $edmond->id, (int) $morrel->id], Scene::query()->findOrFail($s1)->character_ids);

        // The still is made from both sheets, in order, with whose is whose and each costume held.
        $sent = null;
        $characters = \Mockery::mock(\App\Services\Generation\Image\CharacterImageAdapter::class);
        $characters->shouldReceive('generate')->once()->andReturnUsing(function ($prompt, $style, $ratio, $options) use (&$sent) {
            $sent = compact('prompt', 'options');
            throw new \RuntimeException('captured');
        });
        $this->app->instance(\App\Services\Generation\Image\CharacterImageAdapter::class, $characters);
        $fallback = \Mockery::mock(\App\Services\Generation\Image\ImageGenerationAdapter::class);
        $fallback->shouldReceive('generate')->once()->andThrow(new \RuntimeException('stop'));
        $factory = \Mockery::mock(\App\Services\Generation\Image\ImageAdapterFactory::class);
        $factory->shouldReceive('openaiModelOverride')->andReturn(null);
        $factory->shouldReceive('resolve')->andReturn($fallback);
        $this->app->instance(\App\Services\Generation\Image\ImageAdapterFactory::class, $factory);
        Project::withoutEvents(fn () => Project::query()->whereKey($id)->update(['aspect_ratio' => '16:9']));
        try {
            (new \ReflectionMethod(\App\Jobs\GenerateProjectAIImagesJob::class, 'generateSceneImage'))
                ->invoke(new \App\Jobs\GenerateProjectAIImagesJob($id), $fallback, Project::query()->findOrFail($id), Scene::query()->findOrFail($s1));
            $this->fail('the test adapters stop the run');
        } catch (\RuntimeException $e) {
            $this->assertSame('stop', $e->getMessage());
        }
        $this->assertSame(['https://cdn.test/edmond.png', 'https://cdn.test/morrel.png'], $sent['options']['reference_image_urls']);
        $this->assertArrayNotHasKey('reference_image_url', $sent['options']);
        $this->assertStringContainsString('image 1 is Edmond, image 2 is Morrel', $sent['prompt']);
        $this->assertStringContainsString("never give one person another's face or costume", $sent['prompt']);
        $this->assertStringContainsString('Morrel: grey frock coat', $sent['prompt']);
        $this->assertStringContainsString('Widescreen 16:9', $sent['prompt'], 'the frame follows the video');
    }

    /** A spoken line: the character's mouth is synced to the scene's voice once clip and voice exist; narration is not. */
    public function test_a_spoken_line_is_lip_synced_to_its_voice_and_narration_restores_the_clip(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant('creator', 500);
        [$id, [$s1]] = $this->editableVideo($key, $ws->id);
        $tmp = sys_get_temp_dir().'/lipsync-test-'.uniqid();
        mkdir($tmp);
        // A 2 s clip with sound, and a 3 s line: the line runs past the clip.
        \Illuminate\Support\Facades\Process::run(['ffmpeg', '-y', '-loglevel', 'error', '-f', 'lavfi', '-i', 'color=c=gray:s=160x90:d=2', '-f', 'lavfi', '-i', 'sine=f=220:d=2', '-shortest', '-c:v', 'libx264', '-c:a', 'aac', "$tmp/clip.mp4"]);
        \Illuminate\Support\Facades\Process::run(['ffmpeg', '-y', '-loglevel', 'error', '-f', 'lavfi', '-i', 'sine=f=440:d=3', "$tmp/voice.wav"]);
        $asset = fn (array $a) => DB::table('assets')->insertGetId($a + ['workspace_id' => $ws->id, 'title' => 'x', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $clip = $asset(['asset_type' => 'video', 'storage_url' => 'https://b2/clip.mp4', 'mime_type' => 'video/mp4', 'duration_seconds' => 2, 'tags' => json_encode(['ai_animated', 'with_sound'])]);
        $voice = $asset(['asset_type' => 'audio', 'storage_url' => 'https://b2/voice.wav', 'mime_type' => 'audio/wav', 'duration_seconds' => 3]);
        Scene::query()->whereKey($s1)->update(['visual_asset_id' => $clip, 'voice_settings_json' => json_encode(['audio_asset_id' => $voice, 'voice_id' => 'Kore', 'clip_sound' => 'under'])]);
        $this->assertNull(\App\Jobs\LipSyncSceneJob::pending(Scene::query()->find($s1)), 'narration is never lip-synced');

        $storage = \Mockery::mock(\App\Services\Media\StorageService::class);
        $storage->shouldReceive('get')->andReturnUsing(fn ($url) => file_get_contents(str_contains($url, 'clip') ? "$tmp/clip.mp4" : "$tmp/voice.wav"));
        $storage->shouldReceive('put')->andReturn('https://b2/spoken.mp4');
        $sent = [];
        $sync = \Mockery::mock(\App\Services\Generation\Video\ReplicateLipsyncAdapter::class);
        $sync->shouldReceive('sync')->andReturnUsing(function ($video, $audio) use (&$sent, $tmp) {
            $sent[] = (float) trim(\Illuminate\Support\Facades\Process::run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $audio])->output());
            copy("$tmp/clip.mp4", $out = "$tmp/synced-".count($sent).'.mp4');

            return $out;
        });
        $credits = app(CreditService::class);
        $before = $credits->balance($ws->id);

        // Made spoken in the editor: priced as a 3 s sync (the line is longer than the clip), and queued once applied.
        $rev = $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/project")->json('data.revision');
        $change = [['op' => 'update_scene', 'scene_id' => $s1, 'settings' => ['voice_settings_json' => ['delivery' => 'spoken']]]];
        $pid = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $rev, 'changes' => $change])->assertStatus(201)
            ->assertJsonPath('data.credits.max', 36)->json('data.proposal_id');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$pid}/apply")->assertOk()->assertJsonPath('data.failed', 0);
        Bus::assertDispatched(\App\Jobs\LipSyncSceneJob::class, fn ($j) => $j->sceneId === $s1);

        (new \App\Jobs\LipSyncSceneJob($s1))->handle($credits, $storage, $sync);
        $scene = Scene::query()->findOrFail($s1);
        $synced = \App\Models\Asset::query()->findOrFail($scene->visual_asset_id);
        $this->assertNotSame($clip, (int) $synced->getKey(), 'the scene shows the synced clip');
        $this->assertContains('lipsync', $synced->tags);
        $this->assertEqualsWithDelta(3.0, $sent[0], 0.1, 'the voice is padded to cover the longer of clip and line');
        $this->assertSame('under', $scene->voice_settings_json['clip_sound'], "the clip's own sound stays under the line");
        $this->assertSame($clip, (int) $scene->image_generation_settings_json['lipsync_source_asset_id']);
        $this->assertSame($before - 36, $credits->balance($ws->id), '3 s at 12 credits a second');
        $this->assertNull(\App\Jobs\LipSyncSceneJob::pending($scene), 'synced to this voice: nothing more to do');

        // A new voice re-syncs from the clip as it was made, not from the synced one.
        $voice2 = $asset(['asset_type' => 'audio', 'storage_url' => 'https://b2/voice2.wav', 'mime_type' => 'audio/wav', 'duration_seconds' => 3]);
        $scene->forceFill(['voice_settings_json' => ['audio_asset_id' => $voice2] + $scene->voice_settings_json])->save();
        $this->assertSame(['source' => $clip, 'audio' => $voice2, 'visual' => (int) $synced->getKey()], \App\Jobs\LipSyncSceneJob::pending($scene->fresh()));

        // A failed sync is refunded, keeps the clip it had, and is not retried in a loop.
        $broken = \Mockery::mock(\App\Services\Generation\Video\ReplicateLipsyncAdapter::class);
        $broken->shouldReceive('sync')->once()->andThrow(new \RuntimeException('Lip-sync failed: no face'));
        $mid = $credits->balance($ws->id);
        (new \App\Jobs\LipSyncSceneJob($s1))->handle($credits, $storage, $broken);
        $this->assertSame($mid, $credits->balance($ws->id), 'a failed sync is free');
        $this->assertSame((int) $synced->getKey(), (int) $scene->fresh()->visual_asset_id);
        $this->assertStringContainsString('no face', $scene->fresh()->image_generation_settings_json['lipsync_last_error']);
        $this->assertNull(\App\Jobs\LipSyncSceneJob::pending($scene->fresh()), 'left until the clip or voice changes');

        // Back to narration: the clip as it was made, its sound under the voiceover.
        $rev = $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/project")->json('data.revision');
        $pid = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $rev, 'changes' => [['op' => 'update_scene', 'scene_id' => $s1, 'settings' => ['voice_settings_json' => ['delivery' => 'narration']]]]])
            ->assertStatus(201)->assertJsonPath('data.credits.max', 0)->json('data.proposal_id');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$pid}/apply")->assertOk()->assertJsonPath('data.failed', 0);
        $this->assertSame($clip, (int) $scene->fresh()->visual_asset_id);
        $this->assertSame('under', $scene->fresh()->voice_settings_json['clip_sound']);
        array_map('unlink', glob("$tmp/*"));
        rmdir($tmp);
    }

    public function test_editor_export_uses_the_dashboard_export_path(): void
    {
        [$ws, , $key] = $this->tenant();
        [$id] = $this->editableVideo($key, $ws->id);
        $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/exports")->assertOk()->assertJsonPath('data.exports', []);
        $r = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/exports", ['aspect_ratios' => ['9:16']]);
        if ($r->status() === 202) {
            $this->assertSame('9:16', $r->json('data.exports.0.aspect_ratio'));
            $this->assertSame(1, \App\Models\ExportJob::query()->where('project_id', $id)->count());
        } else {
            // The editor refused for a reason of its own (scene readiness); the envelope is ours.
            $r->assertStatus(422);
            $this->assertNotEmpty($r->json('error.code'));
        }
        [, , $keyB] = $this->tenant();
        $this->withToken($keyB)->getJson("/api/developer/v1/videos/{$id}/project")->assertStatus(404);
    }

    public function test_the_in_app_assistant_plans_but_never_applies_on_its_own(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant();
        [$id, [$s1]] = $this->editableVideo($key, $ws->id);

        $this->withToken($key)->getJson('/api/developer/v1/assistant/tools')->assertOk()->assertJsonPath('data.tools.0.name', fn ($n) => is_string($n));

        // Cruise resolves the request into one concrete, priced action, at the price its tool really charges (the voice's
        // engine, fix A2): a stale quote is refused at apply.
        $price = app(\App\Services\CruiseControl\Tools\UpdateSceneScriptTool::class)->estimateCost(Scene::query()->findOrFail($s1)->project, ['scene_id' => $s1]);
        $cruise = $this->createMock(\App\Services\CruiseControl\CruiseControlService::class);
        $cruise->method('resolve')->willReturn([
            'reply_to_user' => 'I can make the hook punchier.', 'action' => null,
            'actions' => [['tool' => 'update_scene_script', 'params' => ['scene_id' => $s1, 'new_text' => 'Still sitting all day? Here is why a standing desk pays for itself.'],
                'diff_lines' => ['Scene 1 script → "Still sitting all day?…"'], 'estimated_cost' => $price, 'confirmation_class' => 'always_prompt', 'affected_section' => 'scene']],
        ]);
        $this->instance(\App\Services\CruiseControl\CruiseControlService::class, $cruise);

        $plan = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/assistant/plans", ['request' => 'Make the hook punchier'])->assertStatus(201)
            ->assertJsonPath('data.credits.max', $price)->assertJsonPath('data.actions.0.tool', 'update_scene_script')->assertJsonPath('data.reply', 'I can make the hook punchier.');
        $this->assertSame('Hook line.', Scene::query()->findOrFail($s1)->script_text, 'planning changes nothing');
        $pid = $plan->json('data.plan_id');

        // The plan cannot be spent on the wrong endpoint, and a changed project refuses it.
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$pid}/apply")->assertStatus(409)->assertJsonPath('error.code', 'quote_kind_mismatch');
        Scene::query()->whereKey($s1)->update(['label' => 'touched', 'updated_at' => now()->addSecond()]);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/assistant/plans/{$pid}/apply")->assertStatus(409)->assertJsonPath('error.code', 'revision_conflict');

        $pid2 = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/assistant/plans", ['request' => 'Make the hook punchier'])->assertStatus(201)->json('data.plan_id');
        $applied = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/assistant/plans/{$pid2}/apply")->assertOk()->assertJsonPath('data.failed', 0);
        $this->assertTrue($applied->json('data.applied.0.ok'));
        $this->assertStringStartsWith('Still sitting all day?', Scene::query()->findOrFail($s1)->script_text, 'applied through Cruise\'s own tool');
        $this->assertSame(1, DB::table('cruise_audit_logs')->where('phase', 'apply')->count(), 'Cruise audited the apply as it does in the editor');
        // Replay is idempotent.
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/assistant/plans/{$pid2}/apply")->assertOk()->assertJsonPath('data.failed', 0);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/assistant/plans/{$pid2}/apply", ['only' => []])
            ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_payload_mismatch');
        $this->withToken($key)->getJson("/api/developer/v1/operations/{$pid2}")->assertOk()
            ->assertJsonPath('data.operation.progress.in_progress_index', null)
            ->assertJsonPath('data.operation.result_recorded', true);
        $this->assertSame(1, DB::table('cruise_audit_logs')->where('phase', 'apply')->count());

        // Nothing resolvable: no plan, nothing to spend.
        $cruise2 = $this->createMock(\App\Services\CruiseControl\CruiseControlService::class);
        $cruise2->method('resolve')->willReturn(['reply_to_user' => "I can't do that yet.", 'action' => null, 'actions' => []]);
        $this->instance(\App\Services\CruiseControl\CruiseControlService::class, $cruise2);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/assistant/plans", ['request' => 'Add a dragon'])->assertOk()->assertJsonPath('data.plan_id', null);
    }

    public function test_a_key_reaches_the_developer_namespace_and_nothing_else(): void
    {
        [, , $key] = $this->tenant();

        foreach (['/api/v1/projects', '/api/v1/me', '/api/v1/billing/status', '/api/v1/api-keys', '/api/v1/social/accounts'] as $path) {
            $this->withToken($key)->getJson($path)->assertStatus(403)->assertJsonPath('error.code', 'api_key_forbidden_path');
        }
        foreach (['/api/v1/cruise/apply', '/api/v1/api-keys', '/api/v1/projects/1/share'] as $path) {
            $this->withToken($key)->postJson($path)->assertStatus(403)->assertJsonPath('error.code', 'api_key_forbidden_path');
        }
        $this->withToken($key)->deleteJson('/api/v1/me')->assertStatus(403);

        $this->withToken($key)->getJson('/api/developer/v1/capabilities')
            ->assertOk()
            ->assertJsonPath('data.plan', 'creator')
            ->assertJsonPath('data.credits.balance', 500)
            ->assertJsonPath('data.video.source_types', ['prompt', 'script', 'url', 'product_description', 'images'])
            ->assertJsonMissingPath('data.billing');
    }

    public function test_a_browser_session_can_call_the_developer_namespace(): void
    {
        [$ws, $u] = $this->tenant();
        $this->withToken($this->sessionToken($u, $ws))->getJson('/api/developer/v1/capabilities')->assertOk();
    }

    public function test_every_plan_reaches_the_api_with_its_own_limits(): void
    {
        [, , $key] = $this->tenant('free');
        $this->withToken($key)->getJson('/api/developer/v1/capabilities')->assertOk()->assertJsonPath('data.plan', 'free')->assertJsonPath('data.limits.max_duration_seconds', 60);
    }

    public function test_a_character_video_is_quoted_at_the_reference_rate(): void
    {
        [$ws, , $key] = $this->tenant();
        $char = \App\Models\Character::query()->create(['workspace_id' => $ws->id, 'name' => 'Maya', 'status' => 'active']);
        $plain = $this->quote($key, ['visual_mode' => 'ai_images'])->assertStatus(201);
        $withChar = $this->quote($key, ['visual_mode' => 'ai_images', 'character_id' => $char->id])->assertStatus(201)->assertJsonPath('data.credits.breakdown.character_reference', true);
        $factory = app(\App\Services\Generation\Image\ImageAdapterFactory::class);
        $this->assertSame($factory->costFor(null), $plain->json('data.credits.breakdown.visual_per_scene'));
        // Quoted at what the image job charges a character still (gpt-image-2 /edits), not the cheaper nano-banana rate.
        $this->assertSame(\App\Services\CreditService::AI_CHARACTER, $withChar->json('data.credits.breakdown.visual_per_scene'));
    }

    public function test_quote_create_poll_and_fetch(): void
    {
        [$ws, , $key] = $this->tenant();

        $quote = $this->quote($key)->assertStatus(201)
            ->assertJsonPath('data.can_afford', true)
            ->assertJsonPath('data.request.visual_mode', 'stock');
        $quoteId = $quote->json('data.quote_id');
        $this->assertStringStartsWith('q_', $quoteId);
        $this->assertGreaterThan(0, $quote->json('data.credits.max'));
        $this->assertSame(0, Project::query()->count(), 'quoting must not create anything');

        $created = $this->create($key, $quoteId)->assertStatus(202)
            ->assertJsonPath('data.video.status', 'generating')
            ->assertJsonPath('data.video.quote_id', $quoteId)
            ->assertJsonPath('data.video.credits.authorized_max', $quote->json('data.credits.max'));
        $id = $created->json('data.video.id');
        $this->assertSame('https://app.test/projects/'.$id.'/editor', $created->json('data.video.project_url'));

        $project = Project::query()->findOrFail($id);
        $this->assertSame((int) $ws->getKey(), (int) $project->workspace_id);
        $this->assertSame('prompt', $project->source_type);
        $this->assertSame('stock', $project->visual_generation_mode);
        $this->assertSame(30, (int) $project->duration_target_seconds);
        $this->assertNotNull($project->api_key_id, 'the creating key is recorded on the project');
        Bus::assertDispatched(GenerateScriptJob::class);
        $this->assertNotNull(ApiQuote::query()->findOrFail($quoteId)->consumed_at);

        $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}")->assertOk()
            ->assertJsonPath('data.video.status', 'generating')
            ->assertJsonPath('data.video.retry_after_seconds', 15)
            ->assertJsonPath('data.video.credits.spent', 0);
        $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/result")->assertStatus(409)
            ->assertJsonPath('error.code', 'not_ready')->assertJsonPath('error.context.status', 'generating');

        // Generation finishes and the automatic export runs.
        Project::withoutEvents(fn () => $project->forceFill(['status' => 'ready_for_review'])->save());
        $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}")->assertOk()->assertJsonPath('data.video.status', 'exporting');

        DB::table('credit_ledger')->insert([
            ['workspace_id' => $ws->id, 'project_id' => $id, 'operation' => 'tts', 'credits' => 9, 'created_at' => now(), 'updated_at' => now()],
            ['workspace_id' => $ws->id, 'project_id' => $id, 'operation' => 'refund:tts', 'credits' => -3, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $assetId = DB::table('assets')->insertGetId(['workspace_id' => $ws->id, 'asset_type' => 'video', 'storage_url' => 'https://b2/x.mp4', 'duration_seconds' => 29.6, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('export_jobs')->insert(['workspace_id' => $ws->id, 'project_id' => $id, 'aspect_ratio' => '9:16', 'file_name' => 'video.mp4', 'queued_at' => now(), 'status' => 'completed', 'output_asset_id' => $assetId, 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}")->assertOk()
            ->assertJsonPath('data.video.status', 'completed')
            ->assertJsonPath('data.video.retry_after_seconds', null)
            ->assertJsonPath('data.video.credits.spent', 6);

        $result = $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/result")->assertOk()
            ->assertJsonPath('data.video.status', 'completed')
            ->assertJsonPath('data.video.duration_seconds', 29.6)
            ->assertJsonPath('data.video.credits.spent', 6);
        $url = $result->json('data.video.download_url');
        $this->assertStringContainsString("/media/assets/{$assetId}?download=1", $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertNull($project->fresh()->share_token, 'fetching the result never makes the project public');
        // Fetching it is recorded as a download through the API (owner, 2026-10-15).
        $this->assertStringContainsString('via=api', $url);
        (include base_path('database/migrations/2026_10_15_200000_create_video_downloads_table.php'))->up();
        $this->get($url);
        $this->assertDatabaseHas('video_downloads', ['asset_id' => $assetId, 'via' => 'api', 'source' => 'editor']);
    }

    public function test_replaying_the_same_idempotency_key_returns_the_same_video(): void
    {
        [, , $key] = $this->tenant();
        $quoteId = $this->quote($key)->json('data.quote_id');
        $first = $this->create($key, $quoteId, 'retry-me')->assertStatus(202)->json('data.video.id');
        $again = $this->create($key, $quoteId, 'retry-me')->assertStatus(200)->json('data.video.id');
        $this->assertSame($first, $again);
        $this->assertSame(1, Project::query()->count());
    }

    public function test_a_consumed_quote_cannot_be_used_for_a_second_video(): void
    {
        [, , $key] = $this->tenant();
        $quoteId = $this->quote($key)->json('data.quote_id');
        $this->create($key, $quoteId, 'one')->assertStatus(202);
        $this->create($key, $quoteId, 'two')->assertStatus(409)->assertJsonPath('error.code', 'quote_consumed');
        $this->assertSame(1, Project::query()->count());
    }

    public function test_an_idempotency_key_cannot_be_reused_for_a_different_quote(): void
    {
        [, , $key] = $this->tenant();
        $this->create($key, $this->quote($key)->json('data.quote_id'), 'same')->assertStatus(202);
        $this->create($key, $this->quote($key)->json('data.quote_id'), 'same')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_key_reused');
        $this->assertSame(1, Project::query()->count());
    }

    public function test_an_expired_quote_is_refused(): void
    {
        [, , $key] = $this->tenant();
        $quoteId = $this->quote($key)->json('data.quote_id');
        ApiQuote::query()->whereKey($quoteId)->update(['expires_at' => now()->subMinute()]);
        $this->create($key, $quoteId)->assertStatus(410)->assertJsonPath('error.code', 'quote_expired');
        $this->assertNull(ApiQuote::query()->findOrFail($quoteId)->consumed_at);
        $this->assertSame(0, Project::query()->count());
    }

    public function test_a_quote_belongs_to_one_workspace(): void
    {
        [, , $keyA] = $this->tenant();
        [, , $keyB] = $this->tenant();
        $quoteId = $this->quote($keyA)->json('data.quote_id');
        $this->create($keyB, $quoteId)->assertStatus(404)->assertJsonPath('error.code', 'quote_not_found');
        $this->assertSame(0, Project::query()->count());
    }

    public function test_create_needs_the_balance_to_cover_the_quoted_maximum(): void
    {
        [$ws, , $key] = $this->tenant();
        $quote = $this->quote($key);
        $max = (int) $quote->json('data.credits.max');
        $ws->forceFill(['credits_monthly' => $max - 1])->save();

        $this->create($key, $quote->json('data.quote_id'))->assertStatus(402)
            ->assertJsonPath('error.code', 'insufficient_credits')
            ->assertJsonPath('error.context.shortage', 1);
        $this->assertNull(ApiQuote::query()->findOrFail($quote->json('data.quote_id'))->consumed_at, 'a refused create gives the quote back');
        $this->assertSame(0, Project::query()->count());
        Bus::assertNotDispatched(GenerateScriptJob::class);
    }

    public function test_a_video_belongs_to_one_workspace(): void
    {
        [, , $keyA] = $this->tenant();
        [, , $keyB] = $this->tenant();
        $id = $this->create($keyA, $this->quote($keyA)->json('data.quote_id'))->json('data.video.id');
        $this->withToken($keyB)->getJson("/api/developer/v1/videos/{$id}")->assertStatus(404);
        $this->withToken($keyB)->getJson("/api/developer/v1/videos/{$id}/result")->assertStatus(404);
    }

    public function test_the_plan_duration_cap_applies_when_quoting(): void
    {
        [, , $key] = $this->tenant('creator'); // caps at 300s
        $this->quote($key, ['duration_seconds' => 400])->assertStatus(422)
            ->assertJsonPath('error.code', 'plan_duration_exceeded')
            ->assertJsonPath('error.context.max_duration_seconds', 300);
        $this->assertSame(0, ApiQuote::query()->count());
    }

    public function test_quote_validation_uses_the_api_envelope(): void
    {
        [, , $key] = $this->tenant();
        $this->quote($key, ['visual_mode' => 'ai_video'])->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonStructure(['error' => ['context' => ['errors' => ['animate_tier']]]]);
        $this->quote($key, ['visual_mode' => 'stock', 'animate_tier' => 'quick'])->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
        $this->quote($key, ['content' => 'short'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_source_content');
        $this->create($key, 'q_nope')->assertStatus(404);
        $this->withToken($key)->postJson('/api/developer/v1/videos', ['quote_id' => 'q_x'])->assertStatus(422)
            ->assertJsonPath('error.code', 'idempotency_key_required');
    }

    public function test_an_ai_video_quote_prices_the_animation(): void
    {
        [, , $key] = $this->tenant();
        $stock = (int) $this->quote($key)->json('data.credits.max');
        $ai = (int) $this->quote($key, ['visual_mode' => 'ai_video', 'animate_tier' => 'quick'])->assertStatus(201)->json('data.credits.max');
        $this->assertGreaterThan($stock, $ai);
    }
    public function test_wrong_targets_never_claim_or_reopen_quotes(): void
    {
        [$ws, , $key] = $this->tenant();
        $target = Project::query()->create(['workspace_id' => $ws->id, 'title' => 'Other target', 'status' => 'draft']);
        foreach (['edit', 'assistant_plan', 'character_image'] as $kind) {
            foreach ([false, true] as $consumed) {
                $id = ApiQuote::newId();
                $quote = ApiQuote::query()->create([
                    'id' => $id, 'workspace_id' => $ws->id,
                    'payload_json' => ['__kind' => $kind, $kind === 'character_image' ? 'character_id' : 'project_id' => 999999],
                    'credits_min' => 0, 'credits_max' => 0, 'expires_at' => now()->addMinutes(10),
                    'consumed_at' => $consumed ? now() : null,
                    'idempotency_key' => $consumed ? $id : null,
                    'project_id' => $consumed ? $target->id : null,
                ]);
                $before = $quote->fresh()->getAttributes();
                $path = match ($kind) {
                    'edit' => "/api/developer/v1/videos/{$target->id}/proposals/{$id}/apply",
                    'assistant_plan' => "/api/developer/v1/videos/{$target->id}/assistant/plans/{$id}/apply",
                    default => "/api/developer/v1/characters/{$target->id}/images",
                };
                $this->withToken($key)->postJson($path, ['quote_id' => $id, 'idempotency_key' => $id])
                    ->assertStatus(409)->assertJsonPath('error.code', 'quote_kind_mismatch');
                $this->assertSame($before, $quote->fresh()->getAttributes());
            }
        }
    }

    public function test_spokesperson_quote_uses_audio_length_not_animation_bucket(): void
    {
        $audio = \App\Models\Asset::query()->create(['duration_seconds' => 30, 'asset_type' => 'audio']);
        $scene = new Scene(['duration_seconds' => 12, 'voice_settings_json' => ['audio_asset_id' => $audio->id]]);
        foreach ([[], ['duration_seconds' => 5], ['duration_seconds' => 10]] as $input) {
            $this->assertSame((int) \App\Services\CreditService::spokespersonCost(30),
                \App\Services\Developer\EditOperations::price('animate', new Project, $scene, ['tier' => 'spokesperson'] + $input));
        }
        $scene->voice_settings_json = [];
        $this->assertSame((int) \App\Services\CreditService::spokespersonCost(12),
            \App\Services\Developer\EditOperations::price('animate', new Project, $scene, ['tier' => 'spokesperson']));
    }

    public function test_editor_dispatch_preserves_clears_and_image_overrides(): void
    {
        $controller = \Mockery::mock(\App\Http\Controllers\Api\V1\Project\ProjectController::class);
        $controller->shouldReceive('update')->once()->withArgs(function ($request, $id) {
            return $id === 123 && $request->all() === ['music_asset_id' => null, 'brand_kit_id' => null, 'channel_id' => null];
        })->andReturn(response()->json(['data' => []]));
        $this->instance(\App\Http\Controllers\Api\V1\Project\ProjectController::class, $controller);
        $sceneController = \Mockery::mock(\App\Http\Controllers\Api\V1\Scene\SceneController::class);
        $sceneController->shouldReceive('generateImage')->once()->withArgs(function ($request, $id) {
            return $id === 456 && $request->all() === ['model_key' => 'gpt-image-2', 'style' => 'cinematic', 'prompt_override' => 'A red bicycle'];
        })->andReturn(response()->json(['data' => []]));
        $this->instance(\App\Http\Controllers\Api\V1\Scene\SceneController::class, $sceneController);
        $project = new Project;
        $project->id = 123;
        $request = \Illuminate\Http\Request::create('/test');
        \App\Services\Developer\EditOperations::execute('update_project', $request, $project,
            ['music_asset_id' => null, 'brand_kit_id' => null, 'channel_id' => null]);
        \App\Services\Developer\EditOperations::execute('generate_image', $request, $project,
            ['scene_id' => 456, 'model_key' => 'gpt-image-2', 'style' => 'cinematic', 'prompt_override' => 'A red bicycle']);
    }
    public function test_content_revisions_detect_same_second_scene_and_project_changes(): void
    {
        $this->freezeTime();
        [$ws] = $this->tenant();
        $project = Project::create(['workspace_id' => $ws->id, 'title' => 'Before']);
        $scene = Scene::create(['project_id' => $project->id, 'scene_order' => 1, 'script_text' => 'Before']);
        $revision = \App\Http\Controllers\Api\Developer\V1\EditorController::revision($project);
        $project->update(['title' => 'After']);
        $next = \App\Http\Controllers\Api\Developer\V1\EditorController::revision($project);
        $this->assertNotSame($revision, $next);
        $scene->update(['script_text' => 'After']);
        $this->assertNotSame($next, \App\Http\Controllers\Api\Developer\V1\EditorController::revision($project));
    }

    public function test_stale_and_superseded_exports_require_explicit_selection(): void
    {
        Schema::table('export_jobs', fn (Blueprint $t) => $t->string('source_fingerprint')->nullable());
        [$ws, , $key] = $this->tenant();
        $project = Project::create(['workspace_id' => $ws->id, 'title' => 'Video', 'status' => 'ready_for_review']);
        $asset = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'video', 'storage_url' => 'https://example.test/video.mp4', 'duration_seconds' => 10]);
        $export = \App\Models\ExportJob::create(['workspace_id' => $ws->id, 'project_id' => $project->id, 'status' => 'completed', 'output_asset_id' => $asset->id, 'queued_at' => now()]);
        $project->update(['music_settings_json' => ['volume' => 10]]);
        $base = "/api/developer/v1/videos/{$project->id}";
        $this->withToken($key)->getJson($base)->assertOk()->assertJsonPath('data.video.status', 'needs_export');
        $this->withToken($key)->getJson($base.'/result')->assertStatus(409)->assertJsonPath('error.code', 'stale_export');
        $this->withToken($key)->getJson($base.'/result?allow_stale=1')->assertStatus(409);
        $this->withToken($key)->getJson($base.'/result?export_id='.$export->id.'&allow_stale=1')->assertOk()->assertJsonPath('data.video.export_id', $export->id);
        \App\Models\ExportJob::create(['workspace_id' => $ws->id, 'project_id' => $project->id, 'status' => 'queued', 'queued_at' => now()]);
        $this->withToken($key)->getJson($base.'/result')->assertStatus(409)->assertJsonPath('error.code', 'not_ready');
    }

    public function test_paid_dependent_edits_require_a_new_quote_after_prior_changes(): void
    {
        [$ws, , $key] = $this->tenant();
        $project = Project::create(['workspace_id' => $ws->id, 'title' => 'Video']);
        $scene = Scene::create(['project_id' => $project->id, 'scene_order' => 1, 'script_text' => 'Before']);
        $revision = \App\Http\Controllers\Api\Developer\V1\EditorController::revision($project);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$project->id}/proposals", [
            'revision' => $revision, 'changes' => [
                ['op' => 'update_scene', 'scene_id' => $scene->id, 'settings' => ['script_text' => 'New narration']],
                ['op' => 'regenerate_voice', 'scene_id' => $scene->id],
            ],
        ])->assertStatus(422)->assertJsonPath('error.code', 'dependent_changes_require_staging');
        $this->assertSame('Before', $scene->fresh()->script_text);
    }

    public function test_agency_shared_pool_charges_and_refunds_keep_the_client_and_key(): void
    {
        $this->enableOperationAccounting();
        [$agency, $user] = $this->tenant('agency', 100);
        $client = Workspace::create(['name' => 'Client', 'plan_tier' => 'creator', 'status' => 'active', 'parent_workspace_id' => $agency->id, 'funding_mode' => 'shared']);
        $client->forceFill(['parent_workspace_id' => $agency->id])->save();
        [$key] = ApiKey::issue($client->id, $user->id, 'Client key', null, 100);
        $id = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($client, 60), $key->id));
        $credits = app(\App\Services\CreditService::class);
        $this->assertTrue($credits->deduct($client->id, 20, 'test'));
        $credits->refund($client->id, 5, 'test');
        $this->assertSame(85, $credits->balance($agency->id));
        $this->assertSame(15, $key->spentThisMonth());
        $this->assertSame(2, DB::table('credit_ledger')->where('workspace_id', $agency->id)->where('spent_by_workspace_id', $client->id)->where('api_key_id', $key->id)->count());
        \App\Services\Developer\OperationAccounting::close($id);
    }

    public function test_retry_requires_a_quote_and_replays_the_authorized_dispatch(): void
    {
        [$ws, , $key] = $this->tenant();
        $project = Project::create(['workspace_id' => $ws->id, 'source_type' => 'prompt', 'source_content_raw' => 'A desk that helps you stand', 'status' => 'failed', 'visual_generation_mode' => 'stock', 'duration_target_seconds' => 30]);
        $path = "/api/developer/v1/videos/{$project->id}";
        $this->withToken($key)->postJson($path.'/retry')->assertStatus(422);
        $quote = $this->withToken($key)->postJson($path.'/retry-quotes')->assertStatus(201)->json('data.quote_id');
        $controller = \Mockery::mock(\App\Http\Controllers\Api\V1\Project\ProjectController::class);
        $controller->shouldReceive('retryGeneration')->once()->andReturn(response()->json(['data' => []], 202));
        $this->instance(\App\Http\Controllers\Api\V1\Project\ProjectController::class, $controller);
        $this->withToken($key)->postJson($path.'/retry', ['quote_id' => $quote])->assertStatus(202)->assertJsonPath('data.retried', true);
        $this->withToken($key)->postJson($path.'/retry', ['quote_id' => $quote])->assertOk()->assertJsonPath('data.retried', true);
    }

    public function test_release_only_reopens_this_executions_unused_claim(): void
    {
        [$ws] = $this->tenant();
        $quote = $this->operationQuote($ws, 10);
        $quote->forceFill(['consumed_at' => now(), 'idempotency_key' => 'one',
            'payload_json' => ['__claim_token' => 'owned']])->save();
        $releaser = new class { use \App\Http\Controllers\Api\Developer\V1\ClaimsQuotes;
            public function release(ApiQuote $q): void { $this->releaseQuote($q); }
        };
        $stale = clone $quote;
        $stale->payload_json = ['__claim_token' => 'other'];
        $releaser->release($stale);
        $this->assertNotNull($quote->fresh()->consumed_at);
        $releaser->release($quote);
        $this->assertNull($quote->fresh()->consumed_at);
        $quote->refresh()->forceFill(['consumed_at' => now(), 'payload_json' => ['__claim_token' => 'owned', 'result' => ['done' => true]]])->save();
        $releaser->release($quote);
        $this->assertNotNull($quote->fresh()->consumed_at);
    }

    public function test_a_render_ticking_along_does_not_move_the_revision_and_clip_sound_can_mute_a_clip(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant();
        [$id, [$s1]] = $this->editableVideo($key, $ws->id);
        $revision = fn () => \App\Http\Controllers\Api\Developer\V1\EditorController::revision(Project::findOrFail($id));
        $before = $revision();
        Scene::query()->whereKey($s1)->update(['image_generation_settings_json' => json_encode(['animation_in_progress' => true, 'animation_prediction_id' => 'p-9', 'animation_started_at' => now()->toIso8601String()])]);
        Project::query()->whereKey($id)->update(['status' => 'generating']);
        $this->assertSame($before, $revision(), 'render bookkeeping is not an edit');
        Scene::query()->whereKey($s1)->update(['label' => 'Changed']);
        $this->assertNotSame($before, $revision());

        // A clip that re-spoke its lines keeps its picture and plays the exact voiceover.
        $clip = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'video', 'mime_type' => 'video/mp4', 'storage_url' => 'https://b2/c.mp4', 'duration_seconds' => 19]);
        Scene::query()->whereKey($s1)->update(['visual_asset_id' => $clip->id, 'voice_settings_json' => json_encode(array_merge((array) Scene::find($s1)->voice_settings_json, ['clip_sound' => 'only']))]);
        $this->applyEditorChanges($key, $id, [['op' => 'clip_sound', 'scene_id' => $s1, 'mode' => 'off']])->assertOk()->assertJsonPath('data.failed', 0);
        $this->assertSame('off', Scene::find($s1)->voice_settings_json['clip_sound']);
        $schema = $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/project/schema")->assertOk();
        $this->assertSame(30, $schema->json('data.settings_schema.animation.happywan.duration_seconds.maximum'));
    }

    public function test_a_proposal_on_an_older_revision_goes_through_when_only_other_scenes_moved(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant();
        [$id, [$s1, $s2]] = $this->editableVideo($key, $ws->id);
        $read = $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/project")->assertOk()->json('data.revision');
        $propose = fn (array $changes) => $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $read, 'changes' => $changes]);
        $label = fn (int $scene, string $text) => [['op' => 'update_scene', 'scene_id' => $scene, 'settings' => ['label' => $text]]];

        // A render starting on scene 2 (its job marks itself running) and a clip landing on it: scene 1 is untouched.
        $other = Scene::find($s2);
        $other->forceFill(['visual_asset_id' => \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'video', 'storage_url' => 'https://b2/clip2.mp4'])->id,
            'image_generation_settings_json' => ['animation_in_progress' => true, 'generation_token' => 'tok-2', 'animation_running_since' => now()->toIso8601String(), 'animation_still_rendering' => true]])->save();
        $propose($label($s1, 'Opening'))->assertStatus(201);

        // The scene the proposal touches changed, a change spans the whole video, or the revision was never read: refused.
        $propose($label($s2, 'Clip'))->assertStatus(409)->assertJsonPath('error.code', 'revision_conflict');
        $propose([['op' => 'reorder_scenes', 'scene_ids' => [$s2, $s1]]])->assertStatus(409);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => 'r_unknown', 'changes' => $label($s1, 'X')])->assertStatus(409);
        Scene::query()->whereKey($s1)->update(['label' => 'Edited elsewhere']);
        $propose($label($s1, 'Opening'))->assertStatus(409);
    }

    public function test_a_proposal_is_refused_only_when_what_it_touches_changed(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant();
        [$id, [$s1, $s2]] = $this->editableVideo($key, $ws->id);
        $propose = function (array $changes) use ($key, $id): string {
            $revision = \App\Http\Controllers\Api\Developer\V1\EditorController::revision(Project::findOrFail($id));

            return $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", compact('revision', 'changes'))->assertStatus(201)->json('data.proposal_id');
        };
        $apply = fn (string $pid) => $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$pid}/apply");
        $edit = fn (string $label) => [['op' => 'update_scene', 'scene_id' => $s1, 'settings' => ['label' => $label]]];

        // A clip lands on the other scene, and this scene's render ticks along: neither is what the edit depends on.
        $pid = $propose($edit('Hook'));
        $other = Scene::find($s2);
        $other->forceFill(['visual_asset_id' => \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'video', 'storage_url' => 'https://b2/clip.mp4'])->id,
            'image_generation_settings_json' => ['animation_in_progress' => false], 'updated_at' => now()->addMinute()])->save();
        $mine = Scene::find($s1);
        $mine->forceFill(['image_generation_settings_json' => array_merge((array) $mine->image_generation_settings_json, ['animation_in_progress' => true, 'animation_prediction_id' => 'p-1', 'animation_prediction_started_at' => now()->toIso8601String()])])->save();
        Project::query()->whereKey($id)->update(['status' => 'exporting', 'generation_status_json' => json_encode(['animation' => 'running'])]);
        $apply($pid)->assertOk()->assertJsonPath('data.failed', 0);
        $this->assertSame('Hook', Scene::find($s1)->label);

        // Its own scene really changed (a new picture): refused, handed back.
        $pid = $propose($edit('Hook two'));
        Scene::query()->whereKey($s1)->update(['visual_asset_id' => $other->visual_asset_id]);
        $apply($pid)->assertStatus(409)->assertJsonPath('error.code', 'revision_conflict');
        $this->assertNull(ApiQuote::query()->findOrFail($pid)->consumed_at);

        // A change over the whole video (reordering) still needs every scene as it was.
        $pid = $propose([['op' => 'reorder_scenes', 'scene_ids' => [$s2, $s1]]]);
        Scene::query()->whereKey($s2)->update(['label' => 'touched']);
        $apply($pid)->assertStatus(409)->assertJsonPath('error.code', 'revision_conflict');
    }

    public function test_the_project_warns_when_a_cast_reference_fights_the_video_style(): void
    {
        [$ws, , $key] = $this->tenant();
        [$id, [$s1, $s2]] = $this->editableVideo($key, $ws->id);
        config(['services.anthropic.key' => 'test-key']);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==');
        Http::fake([
            'https://b2/morrel.png' => Http::response($png, 200, ['Content-Type' => 'image/png']),
            'https://api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => '{"look": "3d_render"}']]]),
        ]);
        $ref = fn (string $url, array $meta = []) => \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'image', 'storage_url' => $url, 'metadata_json' => $meta])->id;
        $morrel = \App\Models\Character::query()->create(['workspace_id' => $ws->id, 'name' => 'Morrel', 'status' => 'active', 'reference_asset_id' => $ref('https://b2/morrel.png')]);
        $edmond = \App\Models\Character::query()->create(['workspace_id' => $ws->id, 'name' => 'Edmond', 'status' => 'active', 'reference_asset_id' => $ref('https://b2/edmond.png', ['look' => 'photo'])]);
        Scene::query()->whereKey($s1)->update(['visual_style' => 'cinematic', 'character_id' => $edmond->id]);
        Scene::query()->whereKey($s2)->update(['visual_style' => 'cinematic', 'character_ids' => json_encode([$morrel->id, $edmond->id])]);

        $warnings = $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/project")->assertOk()->json('data.warnings');
        $this->assertCount(1, $warnings, 'only Morrel: Edmond is already a photo');
        $this->assertSame(['reference_style_mismatch', $morrel->id, '3d_render', 'cinematic'], [$warnings[0]['code'], $warnings[0]['character_id'], $warnings[0]['reference_look'], $warnings[0]['video_style']]);
        $this->assertStringContainsString('photo-real reference', $warnings[0]['message']);
        // Read once, kept on the asset: the second read asks nothing.
        $this->assertSame('3d_render', \App\Models\Asset::find($morrel->reference_asset_id)->metadata_json['look']);
        $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/project")->assertOk()->assertJsonCount(1, 'data.warnings');
        Http::assertSentCount(2);

        // A photo-real reference: no warning.
        $morrel->update(['reference_asset_id' => $ref('https://b2/morrel-real.png', ['look' => 'photo'])]);
        $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/project")->assertOk()->assertJsonCount(0, 'data.warnings');
        $this->assertNull(\App\Services\Generation\Image\StyleLeak::parse('{"look": "claymation"}'));
    }

    public function test_once_a_video_has_named_characters_its_extras_stop_borrowing_their_faces(): void
    {
        [$ws, , $key] = $this->tenant();
        [$id, [$s1, $s2]] = $this->editableVideo($key, $ws->id);
        $card = '3D animated style. Lead character: young man, 19, tousled dark brown hair, blue eyes. Soft front light, muted blues.';
        Project::query()->whereKey($id)->update(['visual_brief' => json_encode(['consistency_card' => $card]), 'character_board_json' => json_encode(['sheet' => 'young man, 19, navy jacket'])]);
        Scene::query()->whereKey([$s1, $s2])->update(['visual_style' => 'cinematic']);
        $crowd = Scene::find($s2)->load('project');
        $suffix = fn (Scene $s) => (new \ReflectionMethod(\App\Jobs\GenerateAIImageJob::class, 'characterBoardSuffix'))
            ->invoke((new \ReflectionClass(\App\Jobs\GenerateAIImageJob::class))->newInstanceWithoutConstructor(), $s);

        // No named characters yet: the one-subject card and sheet still lock the look (minus the 3D sentence).
        $this->assertStringContainsString('Lead character', ScenePrompt::card($crowd));
        $this->assertStringContainsString('must look EXACTLY like this', $suffix($crowd));

        // Morrel joins scene 1: the crowd in scene 2 are extras, not the old lead, and Morrel's boatman is someone else.
        $morrel = \App\Models\Character::query()->create(['workspace_id' => $ws->id, 'name' => 'Morrel', 'status' => 'active']);
        Scene::query()->whereKey($s1)->update(['character_id' => $morrel->id]);
        $crowd = Scene::find($s2)->load('project');
        $this->assertSame('Soft front light, muted blues.', ScenePrompt::card($crowd));
        $this->assertSame(' '.ScenePrompt::EXTRAS_ONLY, $suffix($crowd));
        $this->assertSame(' '.ScenePrompt::EXTRAS_WITH_CAST, $suffix(Scene::find($s1)->load('project')));
    }

    private function applyEditorChanges(string $token, int $id, array $changes): TestResponse
    {
        $revision = \App\Http\Controllers\Api\Developer\V1\EditorController::revision(Project::findOrFail($id));
        $quote = $this->withToken($token)->postJson("/api/developer/v1/videos/{$id}/proposals", compact('revision', 'changes'))->assertStatus(201);
        return $this->withToken($token)->postJson("/api/developer/v1/videos/{$id}/proposals/{$quote->json('data.proposal_id')}/apply");
    }

    public function test_editor_settings_discovery_and_invalid_nested_fields(): void
    {
        [$ws, , $key] = $this->tenant();
        [$id, [$scene]] = $this->editableVideo($key, $ws->id);
        $schema = $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/project/schema")->assertOk();
        $schema->assertJsonPath('data.settings_schema.groups.voice_settings_json.fields.speed.default', 1)
            ->assertJsonPath('data.settings_schema.animation.quick.default_quality', '480p');
        $revision = $schema->json('data.revision');
        foreach ([['voice_settings_json' => ['speed' => 9]], ['motion_settings_json' => ['fit' => 'invented']], ['voice_settings_json' => ['made_up' => 1]], ['image_generation_settings_json' => ['in_progress' => false]]] as $settings) {
            $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $revision, 'changes' => [['op' => 'update_scene', 'scene_id' => $scene, 'settings' => $settings]]])->assertStatus(422);
        }
        $this->applyEditorChanges($key, $id, [['op' => 'update_scene', 'scene_id' => $scene, 'settings' => ['voice_settings_json' => ['speed' => 1.25, 'volume' => 50], 'motion_settings_json' => ['fit' => 'fit']]]])->assertOk()->assertJsonPath('data.failed', 0);
        $saved = Scene::findOrFail($scene);
        $this->assertSame(1.25, $saved->voice_settings_json['speed']);
        $this->assertArrayHasKey('audio_asset_id', $saved->voice_settings_json);
        $this->assertTrue($saved->voice_settings_json['is_outdated']);
        $this->assertSame(['fit' => 'fit'], $saved->motion_settings_json);
    }

    public function test_animation_history_restore_is_owned_scene_bound_and_free(): void
    {
        [$ws, , $key] = $this->tenant();
        [$id, [$scene]] = $this->editableVideo($key, $ws->id);
        $asset = DB::table('assets')->insertGetId(['workspace_id' => $ws->id, 'asset_type' => 'video', 'storage_url' => 'https://b2/old.mp4', 'mime_type' => 'video/mp4']);
        Scene::findOrFail($scene)->update(['image_generation_settings_json' => ['animation_history' => [['asset_id' => $asset]]]]);
        $balance = $ws->fresh()->creditsBalance();
        $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/project")->assertOk()->assertJsonPath('data.scenes.0.animation_history.0.asset_id', $asset);
        $this->applyEditorChanges($key, $id, [['op' => 'use_animation_history', 'scene_id' => $scene, 'asset_id' => $asset]])->assertOk()->assertJsonPath('data.failed', 0);
        $this->assertEquals($asset, Scene::findOrFail($scene)->visual_asset_id);
        $this->assertSame($balance, $ws->fresh()->creditsBalance());
        $this->applyEditorChanges($key, $id, [['op' => 'use_animation_history', 'scene_id' => $scene, 'asset_id' => 999999]])->assertOk()->assertJsonPath('data.applied.0.error.code', 'not_in_history');
        DB::table('assets')->where('id', $asset)->update(['workspace_id' => $ws->id + 99]);
        $this->applyEditorChanges($key, $id, [['op' => 'use_animation_history', 'scene_id' => $scene, 'asset_id' => $asset]])->assertOk()->assertJsonPath('data.applied.0.error.code', 'asset_missing');
    }

    public function test_rewrite_is_direct_apply_and_replay_does_not_generate_again(): void
    {
        [$ws, , $key] = $this->tenant();
        [$id, [$scene]] = $this->editableVideo($key, $ws->id);
        $ai = \Mockery::mock(\App\Services\Generation\AI\AIGenerationAdapter::class);
        $ai->shouldReceive('generate')->once()->andReturn(['content' => 'The exact new line.', 'provider_key' => 'fake', 'model' => 'test', 'tokens_used' => 10]);
        $this->instance(\App\Services\Generation\AI\AIGenerationAdapter::class, $ai);
        $result = $this->applyEditorChanges($key, $id, [['op' => 'rewrite_scene', 'scene_id' => $scene, 'mode' => 'more_documentary']])->assertOk()->assertJsonPath('data.failed', 0);
        $this->assertSame('The exact new line.', Scene::findOrFail($scene)->script_text);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$result->json('data.proposal_id')}/apply")->assertOk();
    }

    public function test_bulk_voice_preserves_skips_locks_and_replay(): void
    {
        [$ws, , $key] = $this->tenant();
        [$id, [$s1, $s2]] = $this->editableVideo($key, $ws->id);
        Scene::findOrFail($s2)->update(['locked_fields_json' => ['voice_settings_json']]);
        $result = $this->applyEditorChanges($key, $id, [['op' => 'rerecord_all']])->assertOk()->assertJsonPath('data.failed', 0)->assertJsonPath('data.applied.0.result.started_count', 1);
        Bus::assertDispatched(\App\Jobs\GenerateTTSJob::class, fn ($job) => $job->sceneIds === [$s1]);
        $this->assertNotEmpty(Scene::findOrFail($s1)->voice_settings_json['is_outdated']);
        $this->assertEmpty(Scene::findOrFail($s2)->voice_settings_json['is_outdated'] ?? false);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$result->json('data.proposal_id')}/apply")->assertOk();
        Bus::assertDispatchedTimes(\App\Jobs\GenerateTTSJob::class, 1);
    }

    public function test_bulk_animation_preserves_shared_render_savings(): void
    {
        [$ws, , $key] = $this->tenant('creator', 2000);
        [$id, [$s1, $s2]] = $this->editableVideo($key, $ws->id);
        $revision = \App\Http\Controllers\Api\Developer\V1\EditorController::revision(Project::findOrFail($id));
        $proposal = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $revision, 'changes' => [['op' => 'animate_all', 'tier' => 'quick']]])->assertStatus(201)->assertJsonPath('data.changes.0.preview.render_count', 1)->assertJsonPath('data.credits.max', 50);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$proposal->json('data.proposal_id')}/apply")->assertOk()->assertJsonPath('data.failed', 0)->assertJsonPath('data.applied.0.result.started_count', 2);
        Bus::assertDispatchedTimes(\App\Jobs\AnimateSceneJob::class, 1);
    }

    public function test_bulk_restyle_keeps_per_scene_prompts_and_returns_skips(): void
    {
        [$ws, , $key] = $this->tenant('creator', 2000);
        [$id, [$s1, $s2]] = $this->editableVideo($key, $ws->id);
        Scene::findOrFail($s2)->update(['image_generation_settings_json' => ['in_progress' => true, 'generation_started_at' => now()->toIso8601String()]]);
        $result = $this->applyEditorChanges($key, $id, [['op' => 'restyle_all', 'style' => 'anime', 'model_key' => 'gpt-image-2']])->assertOk()->assertJsonPath('data.failed', 0)->assertJsonPath('data.applied.0.result.started_count', 1);
        $this->assertCount(1, $result->json('data.applied.0.result.skipped'));
        Bus::assertDispatched(\App\Jobs\GenerateAIImageJob::class, fn ($j) => $j->sceneId === $s1 && $j->style === 'anime' && $j->promptOverride === null);
        Bus::assertDispatchedTimes(\App\Jobs\GenerateAIImageJob::class, 1);
    }

    public function test_recorded_mcp_payloads_reach_project_storage_and_image_job(): void
    {
        $file = getenv('MCP_EDITOR_PAYLOADS');
        if (! $file) $this->markTestSkipped('Run mcp/tests/editor-contract.mjs and set MCP_EDITOR_PAYLOADS for the transport-to-storage check.');
        $records = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        [$ws, , $key] = $this->tenant('creator', 2000);
        [$id, [$scene]] = $this->editableVideo($key, $ws->id);
        Project::findOrFail($id)->update(['music_asset_id' => 999, 'channel_id' => 888, 'brand_kit_id' => 777]);
        $this->applyEditorChanges($key, $id, $records[0]['body']['changes'])->assertOk()->assertJsonPath('data.failed', 0);
        $project = Project::findOrFail($id);
        foreach (['music_asset_id', 'channel_id', 'brand_kit_id'] as $field) $this->assertNull($project->$field);
        $moderation = \Mockery::mock(\App\Services\Moderation\ContentSafetyService::class);
        $moderation->shouldReceive('screenText')->andReturn(null);
        $this->instance(\App\Services\Moderation\ContentSafetyService::class, $moderation);
        $changes = $records[1]['body']['changes']; $changes[0]['scene_id'] = $scene;
        $this->applyEditorChanges($key, $id, $changes)->assertOk()->assertJsonPath('data.failed', 0);
        Bus::assertDispatched(\App\Jobs\GenerateAIImageJob::class, fn ($j) => $j->sceneId === $scene && $j->style === $changes[0]['style'] && $j->modelKey === $changes[0]['model_key'] && $j->promptOverride === $changes[0]['prompt_override']);
    }

    public function test_scene_dispatch_resolves_all_required_controller_dependencies(): void
    {
        [$ws, , $key] = $this->tenant();
        [$id, [$scene]] = $this->editableVideo($key, $ws->id);
        $image = Scene::findOrFail($scene)->visual_asset_id;
        $this->applyEditorChanges($key, $id, [['op' => 'swap_visual', 'scene_id' => $scene, 'visual_asset_id' => $image]])->assertOk()->assertJsonPath('data.failed', 0);
        Scene::findOrFail($scene)->update(['script_text' => '']);
        // The real method must reach its own validation (and not crash on a missing DI argument).
        $this->applyEditorChanges($key, $id, [['op' => 'regenerate_voice', 'scene_id' => $scene]])->assertOk()->assertJsonPath('data.applied.0.error.code', 'invalid_scene_state');
    }

    public function test_bulk_retry_selection_never_requeues_the_completed_scene(): void
    {
        [$ws, , $key] = $this->tenant('creator', 2000);
        [$id, [$s1, $s2]] = $this->editableVideo($key, $ws->id);
        Scene::findOrFail($s1)->update(['image_generation_settings_json' => ['in_progress' => false, 'last_error' => null]]);
        Scene::findOrFail($s2)->update(['image_generation_settings_json' => ['in_progress' => false, 'last_error' => 'provider unavailable']]);
        $this->applyEditorChanges($key, $id, [['op' => 'restyle_all', 'style' => 'anime', 'scene_ids' => [$s2]]])->assertOk()->assertJsonPath('data.failed', 0)->assertJsonPath('data.applied.0.result.scenes.0.scene_id', $s2);
        Bus::assertDispatched(\App\Jobs\GenerateAIImageJob::class, fn ($job) => $job->sceneId === $s2);
        Bus::assertNotDispatched(\App\Jobs\GenerateAIImageJob::class, fn ($job) => $job->sceneId === $s1);
    }

    public function test_bulk_scope_and_stale_proposals_are_refused_before_dispatch(): void
    {
        [$ws, , $key] = $this->tenant('creator', 2000);
        [$id, [$s1]] = $this->editableVideo($key, $ws->id);
        $revision = \App\Http\Controllers\Api\Developer\V1\EditorController::revision(Project::findOrFail($id));
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $revision, 'changes' => [['op' => 'rerecord_all', 'scene_ids' => [999999]]]])->assertStatus(422)->assertJsonPath('error.code', 'invalid_scene');
        $proposal = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $revision, 'changes' => [['op' => 'rerecord_all']]])->assertStatus(201);
        Scene::findOrFail($s1)->update(['script_text' => 'Changed after quote.']);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$proposal->json('data.proposal_id')}/apply")->assertStatus(409);
        Bus::assertNotDispatched(\App\Jobs\GenerateTTSJob::class);
        Project::findOrFail($id)->update(['visual_brief' => ['ugc_format' => 'one_shot']]);
        $revision = \App\Http\Controllers\Api\Developer\V1\EditorController::revision(Project::findOrFail($id));
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $revision, 'changes' => [['op' => 'rerecord_all']]])->assertStatus(422)->assertJsonPath('error.code', 'whole_video_edit_unsupported');
    }

    public function test_bulk_spokesperson_quote_uses_each_saved_engine(): void
    {
        [$ws, , $key] = $this->tenant('creator', 5000);
        [$id, [$s1, $s2]] = $this->editableVideo($key, $ws->id);
        foreach ([$s1 => 'fabric', $s2 => 'omni_human'] as $sid => $engine) {
            Scene::findOrFail($sid)->update(['duration_seconds' => 12, 'image_generation_settings_json' => ['lipsync_engine' => $engine]]);
        }
        $revision = \App\Http\Controllers\Api\Developer\V1\EditorController::revision(Project::findOrFail($id));
        $expected = \App\Services\CreditService::spokespersonCost(12, 'fabric') + \App\Services\CreditService::spokespersonCost(12, 'omni_human');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $revision, 'changes' => [['op' => 'animate_all', 'tier' => 'spokesperson']]])->assertStatus(201)->assertJsonPath('data.credits.max', $expected)->assertJsonPath('data.changes.0.preview.scenes.0.lipsync_engine', 'fabric');
    }

    private function enableOperationAccounting(): void
    {
        if (! Schema::hasTable('api_operations')) (require database_path('migrations/2026_09_25_200000_create_api_operations.php'))->up();
        config(['developer.operation_accounting' => true]);
        \Illuminate\Support\Facades\Context::forgetHidden(\App\Services\Developer\OperationAccounting::CONTEXT);
    }

    private function operationQuote(Workspace $ws, int $maximum): ApiQuote
    {
        return ApiQuote::create(['id' => ApiQuote::newId(), 'workspace_id' => $ws->id,
            'payload_json' => [], 'credits_min' => $maximum, 'credits_max' => $maximum,
            'expires_at' => now()->addMinutes(10)]);
    }

    public function test_operation_reserves_key_cap_before_jobs_have_charged(): void
    {
        $this->enableOperationAccounting();
        [$ws, , $token] = $this->tenant('creator', 500);
        $key = ApiKey::resolve($token);
        $key->update(['spend_cap_credits' => 100]);
        $id = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, 100), $key->id));
        $this->assertTrue($key->wouldExceedCap(1));
        $this->assertSame(100, \App\Services\Developer\OperationAccounting::reserved($ws->id));
        try {
            DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, 1), $key->id));
            $this->fail('A pending reservation must consume the key cap.');
        } catch (\DomainException $e) {
            $this->assertSame('key_spend_cap_reached', $e->getMessage());
        }
        \App\Services\Developer\OperationAccounting::close($id);
        $this->assertFalse($key->wouldExceedCap(100));
    }

    public function test_operation_debits_and_refunds_are_attributed_and_bounded(): void
    {
        $this->enableOperationAccounting();
        [$ws, , $token] = $this->tenant('creator', 500);
        $key = ApiKey::resolve($token);
        $id = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, 100), $key->id));
        $credits = app(\App\Services\CreditService::class);
        $this->assertTrue($credits->deduct($ws->id, 70, 'test', []));
        try { $credits->deduct($ws->id, 31, 'test', []); $this->fail('An accounted budget refusal must stop execution.'); }
        catch (\App\Services\Developer\OperationBudgetExceeded $e) { $this->assertSame(402, $e->getStatusCode()); }
        $this->assertSame(70, $key->spentThisMonth());
        $this->assertSame(30, \App\Services\Developer\OperationAccounting::reserved($ws->id));
        $credits->refund($ws->id, 20, 'test');
        $this->assertSame(50, $key->spentThisMonth());
        $this->assertSame(450, $credits->balance($ws->id));
        $this->assertSame(2, DB::table('credit_ledger')->where('api_operation_id', $id)->where('api_key_id', $key->id)->count());
        \App\Services\Developer\OperationAccounting::queued($id, 'parent-job');
        \App\Services\Developer\OperationAccounting::queued($id, 'child-job');
        \App\Services\Developer\OperationAccounting::close($id);
        \App\Services\Developer\OperationAccounting::close($id, 'parent-job');
        $this->assertSame(50, \App\Services\Developer\OperationAccounting::reserved($ws->id));
        \App\Services\Developer\OperationAccounting::close($id, 'child-job', true);
        $this->assertSame(0, \App\Services\Developer\OperationAccounting::reserved($ws->id));
        $this->assertSame('failed', DB::table('api_operations')->where('id', $id)->value('status'));
        try { $credits->deduct($ws->id, 1, 'late-job'); $this->fail('A settled operation must not charge.'); }
        catch (\App\Services\Developer\OperationBudgetExceeded $e) { $this->assertSame(402, $e->getStatusCode()); }
        \Illuminate\Support\Facades\Context::forgetHidden(\App\Services\Developer\OperationAccounting::CONTEXT);
        $this->assertTrue($credits->deduct($ws->id, 1, 'dashboard'));
        $this->assertSame(50, $key->spentThisMonth());
    }

    public function test_dashboard_cannot_spend_reserved_credits_and_rotation_keeps_holds(): void
    {
        $this->enableOperationAccounting();
        [$ws, $user, $token] = $this->tenant('creator', 100);
        $key = ApiKey::resolve($token);
        $key->update(['spend_cap_credits' => 100]);
        DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, 100), $key->id));
        \Illuminate\Support\Facades\Context::forgetHidden(\App\Services\Developer\OperationAccounting::CONTEXT);
        $this->assertFalse(app(\App\Services\CreditService::class)->deduct($ws->id, 1, 'dashboard'));
        [$newKey] = ApiKey::issue($ws->id, $user->id, 'Rotated', null, 100, $key->id);
        $this->assertTrue($newKey->wouldExceedCap(1));
    }
    public function test_pending_quote_replay_returns_status_without_reexecution(): void
    {
        [$ws, , $key] = $this->tenant();
        $quote = $this->operationQuote($ws, 10);
        $quote->forceFill(['consumed_at' => now(), 'idempotency_key' => 'original'])->save();
        $this->create($key, $quote->id, 'original')->assertStatus(202)
            ->assertJsonPath('data.operation.state', 'running')
            ->assertJsonPath('data.operation.quote_id', $quote->id);
        $this->assertSame(0, Project::count());
        $this->create($key, $quote->id, 'replacement')->assertStatus(409)->assertJsonPath('error.code', 'quote_consumed');
        $this->withToken($key)->getJson('/api/developer/v1/operations/'.$quote->id)
            ->assertOk()->assertJsonPath('data.operation.result_recorded', false);
        [, , $otherKey] = $this->tenant();
        $this->withToken($otherKey)->getJson('/api/developer/v1/operations/'.$quote->id)->assertStatus(404);
    }

    public function test_stalled_operation_is_reported_without_releasing_its_hold(): void
    {
        $this->enableOperationAccounting();
        [$ws, , $token] = $this->tenant();
        $quote = $this->operationQuote($ws, 100);
        $quote->forceFill(['consumed_at' => now(), 'idempotency_key' => 'original'])->save();
        $id = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($quote, ApiKey::resolve($token)->id));
        // Simulate a killed request, not an exception that executes finally.
        \Illuminate\Support\Facades\Context::forgetHidden(\App\Services\Developer\OperationAccounting::CONTEXT);
        DB::table('api_quotes')->where('id', $quote->id)->update(['updated_at' => now()->subHours(2)]);
        DB::table('api_operations')->where('id', $id)->update(['updated_at' => now()->subHours(2)]);
        $this->withToken($token)->getJson('/api/developer/v1/operations/'.$quote->id)
            ->assertOk()->assertJsonPath('data.operation.state', 'needs_attention')
            ->assertJsonPath('data.operation.credits.reserved', 100);
        $this->assertSame(100, \App\Services\Developer\OperationAccounting::reserved($ws->id));
        $this->assertFalse((bool) DB::table('api_operations')->where('id', $id)->value('producer_closed'));
    }

    public function test_operation_context_follows_real_sync_queue_and_child_jobs(): void
    {
        $this->enableOperationAccounting();
        Bus::swap(new \Illuminate\Bus\Dispatcher(app()));
        Bus::pipeThrough([\App\Services\Developer\AccountedJob::class]);
        [$ws, , $token] = $this->tenant('creator', 100);
        $key = ApiKey::resolve($token);
        $id = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, 40), $key->id));
        \Illuminate\Support\Facades\Queue::connection('sync')->push(new OperationAccountingProbeJob($ws->id, true));
        $this->assertSame(20, $key->spentThisMonth());
        $this->assertSame(2, DB::table('api_operation_jobs')->where('operation_id', $id)->where('status', 'completed')->count());
        \App\Services\Developer\OperationAccounting::close($id);
        $this->assertSame(0, \App\Services\Developer\OperationAccounting::reserved($ws->id));
    }
    public function test_accounted_job_passes_through_the_synchronous_dispatches_it_triggers(): void
    {
        // ShouldBroadcastNow events and dispatchSync inside a job run through
        // the same Bus pipes; they must not count as a second attempt (the
        // production stall: GenerationProgressed fenced its own operation).
        $this->enableOperationAccounting();
        Bus::swap(new \Illuminate\Bus\Dispatcher(app()));
        Bus::pipeThrough([\App\Services\Developer\AccountedJob::class]);
        [$ws, , $token] = $this->tenant('creator', 100);
        $key = ApiKey::resolve($token);
        $id = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, 40), $key->id));
        \Illuminate\Support\Facades\Queue::connection('sync')->push(new OperationAccountingScenarioJob($ws->id, 'nested'));
        $this->assertSame(10, $key->spentThisMonth());
        $this->assertSame('running', DB::table('api_operations')->where('id', $id)->value('status'));
        $this->assertSame(['completed'], DB::table('api_operation_jobs')->where('operation_id', $id)->pluck('status')->all());
        \App\Services\Developer\OperationAccounting::close($id);
        $this->assertSame('completed', DB::table('api_operations')->where('id', $id)->value('status'));
    }

    public function test_accounted_job_failing_before_any_charge_settles_like_an_ordinary_failure(): void
    {
        $this->enableOperationAccounting();
        Bus::swap(new \Illuminate\Bus\Dispatcher(app()));
        Bus::pipeThrough([\App\Services\Developer\AccountedJob::class]);
        [$ws, , $token] = $this->tenant('creator', 100);
        $key = ApiKey::resolve($token);
        $id = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, 40), $key->id));
        try {
            \Illuminate\Support\Facades\Queue::connection('sync')->push(new OperationAccountingScenarioJob($ws->id, 'throw_before'));
            $this->fail('expected the job exception to surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('probe: before charge', $e->getMessage());
        }
        $this->assertSame(0, $key->spentThisMonth());
        $this->assertSame('running', DB::table('api_operations')->where('id', $id)->value('status')); // the request is still the producer
        \App\Services\Developer\OperationAccounting::close($id); // producer done; the failed job settles it
        $op = DB::table('api_operations')->where('id', $id)->first();
        $this->assertSame('failed', $op->status);
        $this->assertSame(0, (int) $op->reserved_credits);
        $this->assertSame(['failed'], DB::table('api_operation_jobs')->where('operation_id', $id)->pluck('status')->all());
    }

    public function test_accounted_job_failing_after_a_charge_fences_the_operation(): void
    {
        $this->enableOperationAccounting();
        Bus::swap(new \Illuminate\Bus\Dispatcher(app()));
        Bus::pipeThrough([\App\Services\Developer\AccountedJob::class]);
        [$ws, , $token] = $this->tenant('creator', 100);
        $key = ApiKey::resolve($token);
        $id = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, 40), $key->id));
        try {
            \Illuminate\Support\Facades\Queue::connection('sync')->push(new OperationAccountingScenarioJob($ws->id, 'throw_after'));
            $this->fail('expected the job exception to surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('probe: after charge', $e->getMessage());
        }
        $this->assertSame(10, $key->spentThisMonth());
        $op = DB::table('api_operations')->where('id', $id)->first();
        $this->assertSame('needs_attention', $op->status);
        $this->assertSame(10, (int) $op->spent_credits);
        $this->assertSame(30, (int) $op->reserved_credits);
        $this->assertSame(['failed'], DB::table('api_operation_jobs')->where('operation_id', $id)->pluck('status')->all());
    }

    public function test_a_job_that_charges_per_delivered_unit_is_retried_after_a_charge_instead_of_fencing(): void
    {
        // 2026-10-09: scene 3's voice failed after scenes 1-2 were charged, and the fence held 368 credits overnight.
        $this->enableOperationAccounting();
        Bus::swap(new \Illuminate\Bus\Dispatcher(app()));
        Bus::pipeThrough([\App\Services\Developer\AccountedJob::class]);
        [$ws, , $token] = $this->tenant('creator', 100);
        $key = ApiKey::resolve($token);
        $id = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, 40), $key->id));
        try {
            \Illuminate\Support\Facades\Queue::connection('sync')->push(new RepeatableScenarioJob($ws->id));
            $this->fail('expected the job exception to surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('probe: after charge', $e->getMessage());
        }
        $op = DB::table('api_operations')->where('id', $id)->first();
        $this->assertSame('running', $op->status, 'not fenced');
        $this->assertSame(10, (int) $op->spent_credits);
        \App\Services\Developer\OperationAccounting::close($id);
        $op = DB::table('api_operations')->where('id', $id)->first();
        $this->assertSame(['failed', 0, 10], [$op->status, (int) $op->reserved_credits, (int) $op->spent_credits], 'the unused hold goes back');
    }

    public function test_a_job_that_refunded_itself_is_not_fenced_by_a_siblings_parallel_charge(): void
    {
        // 2026-12-21: clip 9 was refused and refunded while clip 10 was charged; the operation's total moved, so clip 9
        // looked like it kept a charge, the operation was fenced, and the clips still queued or rendering were lost.
        $this->enableOperationAccounting();
        Bus::swap(new \Illuminate\Bus\Dispatcher(app()));
        Bus::pipeThrough([\App\Services\Developer\AccountedJob::class]);
        [$ws, , $token] = $this->tenant('creator', 100);
        $key = ApiKey::resolve($token);
        $id = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, 40), $key->id));
        try {
            \Illuminate\Support\Facades\Queue::connection('sync')->push(new OperationAccountingScenarioJob($ws->id, 'refund_while_sibling_charges'));
            $this->fail('expected the job exception to surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('probe: refunded', $e->getMessage());
        }
        $op = DB::table('api_operations')->where('id', $id)->first();
        $this->assertSame('running', $op->status, 'not fenced');
        $this->assertSame(5, (int) $op->spent_credits, 'only the sibling\'s charge stays');
        // The sync queue does not retry, so the job's own record ends failed; the operation settles normally.
        \App\Services\Developer\OperationAccounting::close($id);
        $this->assertSame('failed', DB::table('api_operations')->where('id', $id)->value('status'));
    }

    public function test_a_running_job_can_still_queue_free_follow_up_work_after_its_operation_is_fenced(): void
    {
        // 2026-12-21: a clip finished after a sibling fenced the operation; queueing its follow-up threw, so the clip
        // was failed and refunded although the provider had made it.
        $this->enableOperationAccounting();
        [$ws, , $token] = $this->tenant('creator', 100);
        $key = ApiKey::resolve($token);
        $id = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, 40), $key->id));
        DB::table('api_operations')->where('id', $id)->update(['status' => 'needs_attention']);
        \Illuminate\Support\Facades\Context::addHidden(\App\Services\Developer\OperationAccounting::CONTEXT, $id);
        try {
            try {
                \App\Services\Developer\OperationAccounting::queued($id, 'from-a-request');
                $this->fail('new work from a request is still refused');
            } catch (\DomainException) {}
            \Illuminate\Support\Facades\Context::addHidden('wyv_api_job', 'running-job');
            $this->assertFalse(\App\Services\Developer\OperationAccounting::queued($id, 'follow-up'));
            $this->assertSame(0, DB::table('api_operation_jobs')->where('operation_id', $id)->count());
            try {
                app(\App\Services\CreditService::class)->deduct($ws->id, 10, 'queue-probe');
                $this->fail('the detached job cannot charge');
            } catch (\App\Services\Developer\OperationBudgetExceeded) {}
        } finally {
            \Illuminate\Support\Facades\Context::forgetHidden('wyv_api_job');
            \Illuminate\Support\Facades\Context::forgetHidden(\App\Services\Developer\OperationAccounting::CONTEXT);
        }
    }

    public function test_an_operator_releases_a_fenced_operations_unused_hold_with_evidence(): void
    {
        $this->enableOperationAccounting();
        [$ws, $owner, $token] = $this->tenant('creator', 100);
        $key = ApiKey::resolve($token);
        $id = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, 40), $key->id));
        if (! Schema::hasTable('admin_audit_logs')) (require database_path('migrations/2026_04_23_000001_create_admin_audit_logs_table.php'))->up();
        DB::table('api_operations')->where('id', $id)->update(['status' => 'needs_attention', 'spent_credits' => 6, 'reserved_credits' => 34]);
        DB::table('api_operation_jobs')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'operation_id' => $id, 'status' => 'failed', 'created_at' => now(), 'updated_at' => now()]);
        $email = $owner->email;
        $this->artisan('api:release-hold', ['operation' => $id, '--admin' => $email])->assertFailed(); // no evidence
        $this->artisan('api:release-hold', ['operation' => $id, '--admin' => $email, '--evidence' => 'scene 3 refused by Gemini E005'])->assertSuccessful();
        $this->assertSame(34, (int) DB::table('api_operations')->where('id', $id)->value('reserved_credits'), 'without --confirm it only reports');
        $this->artisan('api:release-hold', ['operation' => $id, '--admin' => $email, '--evidence' => 'scene 3 refused by Gemini E005', '--confirm' => true])->assertSuccessful();
        $op = DB::table('api_operations')->where('id', $id)->first();
        $this->assertSame(['failed', 0, 6], [$op->status, (int) $op->reserved_credits, (int) $op->spent_credits]);
        $audit = DB::table('admin_audit_logs')->where('action', 'api_operation.release_hold')->first();
        $this->assertNull($audit->target_id, 'the numeric column stays empty on Postgres');
        $this->assertSame($id, json_decode($audit->payload_json, true)['operation_id']);
        // A job that may still run blocks it.
        $other = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, 20), $key->id));
        DB::table('api_operations')->where('id', $other)->update(['status' => 'needs_attention']);
        DB::table('api_operation_jobs')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'operation_id' => $other, 'status' => 'running', 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('api:release-hold', ['operation' => $other, '--admin' => $email, '--evidence' => 'checked it', '--confirm' => true])->assertFailed();
    }

    public function test_held_credits_follow_the_states_review_keeps_only_what_is_uncertain_and_nothing_is_held_past_a_day(): void
    {
        // Owner, 2026-10-10: held -> charged -> released; under review holds only the uncertain part; 24 hours at most.
        $this->enableOperationAccounting();
        config(['developer.limits.max_active_videos' => 0]);
        [$ws, , $token] = $this->tenant('creator', 1000);
        $key = ApiKey::resolve($token);
        $op = fn (int $max) => DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, $max), $key->id));
        $job = fn (string $id, string $status) => DB::table('api_operation_jobs')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'operation_id' => $id, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        $row = fn (string $id) => DB::table('api_operations')->where('id', $id)->first();

        // Under review with every job stopped: nothing is uncertain, so the whole remainder comes back.
        $fenced = $op(40); $job($fenced, 'failed');
        DB::table('api_operations')->where('id', $fenced)->update(['status' => 'needs_attention', 'spent_credits' => 6, 'reserved_credits' => 34]);
        $this->assertSame('under_review', \App\Services\Developer\CreditHolds::state($row($fenced)));
        // A job that may still run could charge anything left: that one keeps its hold.
        $live = $op(30); $job($live, 'released');
        DB::table('api_operations')->where('id', $live)->update(['status' => 'needs_attention']);
        $this->artisan('credits:settle-holds')->assertSuccessful();
        $this->assertSame([0, 'released'], [(int) $row($fenced)->reserved_credits, \App\Services\Developer\CreditHolds::state($row($fenced))]);
        $this->assertSame(6, (int) $row($fenced)->spent_credits, 'what was charged stays charged');
        $this->assertSame(0, (int) $row($fenced)->capacity_slots, 'a stopped review no longer counts as an active video');
        $this->assertSame(1, (int) $row($live)->capacity_slots);
        $this->assertSame(30, (int) $row($live)->reserved_credits);

        // Past a day, nothing stays held: a review keeps its status for the team with nothing held, and an abandoned
        // running request closes. A recent one, or one with work still running, is left alone.
        DB::table('api_operations')->where('id', $live)->update(['created_at' => now()->subHours(25)]);
        $abandoned = $op(20); DB::table('api_operations')->where('id', $abandoned)->update(['created_at' => now()->subHours(25)]);
        $busy = $op(20); $job($busy, 'running'); DB::table('api_operations')->where('id', $busy)->update(['created_at' => now()->subHours(25)]);
        $recent = $op(20);
        $input = $op(15); DB::table('api_operations')->where('id', $input)->update(['status' => 'needs_input', 'created_at' => now()->subHours(25)]);
        $this->artisan('credits:settle-holds')->assertSuccessful();
        $this->assertSame(0, (int) $row($input)->reserved_credits, 'an old hold is released whatever state it was left in');
        $this->assertSame(['needs_attention', 0], [$row($live)->status, (int) $row($live)->reserved_credits]);
        $this->assertSame(['failed', 0], [$row($abandoned)->status, (int) $row($abandoned)->reserved_credits]);
        $this->assertSame(['running', 20], [$row($busy)->status, (int) $row($busy)->reserved_credits]);
        $this->assertSame(['running', 20], [$row($recent)->status, (int) $row($recent)->reserved_credits]);
    }

    public function test_deleting_a_video_releases_what_its_requests_still_hold(): void
    {
        $this->enableOperationAccounting();
        [$ws, , $token] = $this->tenant('creator', 1000);
        $key = ApiKey::resolve($token);
        $quote = $this->operationQuote($ws, 50);
        $id = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($quote, $key->id));
        DB::table('api_quotes')->where('id', $quote->id)->update(['project_id' => 4242]);
        DB::table('api_operations')->where('id', $id)->update(['status' => 'needs_attention', 'spent_credits' => 6, 'reserved_credits' => 44]);
        $this->assertSame(44, \App\Services\Developer\CreditHolds::releaseForProject(4242, $ws->id));
        $this->assertSame(['cancelled', 0, 6], [DB::table('api_operations')->where('id', $id)->value('status'), (int) DB::table('api_operations')->where('id', $id)->value('reserved_credits'), (int) DB::table('api_operations')->where('id', $id)->value('spent_credits')]);
        $this->assertSame(0, \App\Services\Developer\CreditHolds::releaseForProject(4242, $ws->id + 1), 'another workspace releases nothing');
        // A UGC request lists its takes' projects in the quote's payload, and ends only when every take is deleted:
        // deleting one take never strands the others.
        $ugc = $this->operationQuote($ws, 30);
        $ugcOp = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($ugc, $key->id));
        DB::table('api_quotes')->where('id', $ugc->id)->update(['payload_json' => json_encode(['__kind' => 'ugc', 'project_ids' => [278, 279]])]);
        $take = \App\Models\Project::query()->create(['workspace_id' => $ws->id, 'title' => 'Take 1', 'status' => 'generating']);
        DB::table('api_quotes')->where('id', $ugc->id)->update(['payload_json' => json_encode(['__kind' => 'ugc', 'project_ids' => [$take->id, 279]])]);
        $this->assertSame(0, \App\Services\Developer\CreditHolds::releaseForProject(279, $ws->id));
        $this->assertSame('running', DB::table('api_operations')->where('id', $ugcOp)->value('status'));
        $take->delete();
        $this->assertSame(30, \App\Services\Developer\CreditHolds::releaseForProject($take->id, $ws->id));
        $this->assertSame('cancelled', DB::table('api_operations')->where('id', $ugcOp)->value('status'));
        // A character-image request keeps a generation id in project_id: deleting a project with that number leaves it.
        $img = $this->operationQuote($ws, 10);
        $imgOp = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($img, $key->id));
        DB::table('api_quotes')->where('id', $img->id)->update(['project_id' => 5151, 'payload_json' => json_encode(['__kind' => 'character_image'])]);
        $this->assertSame(0, \App\Services\Developer\CreditHolds::releaseForProject(5151, $ws->id));
        $this->assertSame('running', DB::table('api_operations')->where('id', $imgOp)->value('status'));
    }

    public function test_a_refused_charge_still_fences_even_a_job_that_charges_per_delivered_unit(): void
    {
        $this->enableOperationAccounting();
        Bus::swap(new \Illuminate\Bus\Dispatcher(app()));
        Bus::pipeThrough([\App\Services\Developer\AccountedJob::class]);
        [$ws, , $token] = $this->tenant('creator', 100);
        $key = ApiKey::resolve($token);
        $id = DB::transaction(fn () => \App\Services\Developer\OperationAccounting::reserve($this->operationQuote($ws, 40), $key->id));
        try {
            \Illuminate\Support\Facades\Queue::connection('sync')->push(new RepeatableBudgetScenarioJob($ws->id));
            $this->fail('expected the job exception to surface');
        } catch (\App\Services\Developer\OperationBudgetExceeded) {}
        $this->assertSame('needs_attention', DB::table('api_operations')->where('id', $id)->value('status'));
    }

    public function test_media_upload_validates_bytes_and_is_workspace_scoped(): void
    {
        [$ws, , $key] = $this->tenant();
        [, , $foreign] = $this->tenant();
        $storage = $this->createMock(\App\Services\Media\StorageService::class);
        $storage->method('put')->willReturn('https://assets.test/sample.png');
        $storage->method('url')->willReturn('https://assets.test/sample.png');
        $this->instance(\App\Services\Media\StorageService::class, $storage);
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6zd8AAAAASUVORK5CYII=';
        $body = ['title' => 'Reference', 'asset_type' => 'image', 'content_base64' => $png];
        $created = $this->withToken($key)->postJson('/api/developer/v1/assets', $body)->assertCreated();
        $id = $created->json('data.asset.id');
        $this->assertSame((string) $ws->id, (string) \App\Models\Asset::find($id)->workspace_id);
        $this->withToken($key)->getJson("/api/developer/v1/assets/{$id}")->assertOk()->assertJsonPath('data.asset.transcription_status', 'not_requested');
        $this->withToken($foreign)->getJson("/api/developer/v1/assets/{$id}")->assertNotFound();
        $this->withToken($key)->postJson('/api/developer/v1/assets', array_replace($body, ['asset_type' => 'video']))->assertStatus(422)->assertJsonPath('error.code', 'invalid_media_type');
        $this->withToken($key)->postJson('/api/developer/v1/assets', array_replace($body, ['content_base64' => base64_encode('<svg/>')]))->assertStatus(422);
        $this->withToken($key)->postJson('/api/developer/v1/assets', array_replace($body, ['content_base64' => 'not base64!']))->assertStatus(422);
        $this->withToken($key)->getJson('/api/developer/v1/library?type=image&q=Reference')->assertOk()->assertJsonPath('meta.total', 1);
        $this->withToken($foreign)->getJson('/api/developer/v1/library?type=image')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_audio_upload_queues_transcription_and_rejects_oversized_multipart(): void
    {
        [$ws, , $key] = $this->tenant();
        $storage = $this->createMock(\App\Services\Media\StorageService::class);
        $storage->method('put')->willReturn('https://assets.test/sample.wav');
        $this->instance(\App\Services\Media\StorageService::class, $storage);
        $wav = 'RIFF'.pack('V', 36 + 480).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16).'data'.pack('V', 480).str_repeat("\0", 480);
        $upload = $this->withToken($key)->postJson('/api/developer/v1/assets', ['title' => 'Narration', 'asset_type' => 'audio', 'content_base64' => base64_encode($wav)])->assertCreated();
        $upload->assertJsonPath('data.asset.transcription_status', 'queued');
        Bus::assertDispatched(\App\Jobs\TranscribeAssetJob::class);
        $id = $upload->json('data.asset.id');
        $this->withToken($key)->getJson("/api/developer/v1/assets/{$id}")->assertOk()->assertJsonPath('data.asset.ready_for_audio_only', true)->assertJsonPath('data.asset.ready_for_audio_and_script', false);
        $this->withToken($key)->getJson('/api/developer/v1/library?type=audio')->assertOk()->assertJsonPath('meta.total', 1);
        $this->withToken($key)->getJson('/api/developer/v1/library?type=sound')->assertOk();
        $file = \Illuminate\Http\UploadedFile::fake()->create('large.mp4', 102401, 'video/mp4');
        $this->withToken($key)->post('/api/developer/v1/assets', ['title' => 'Oversized', 'asset_type' => 'video', 'asset_file' => $file], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(1, \App\Models\Asset::count());
    }

    public function test_clone_requires_consent_reuses_sample_and_preserves_quota_and_scope(): void
    {
        [$ws, $user, $key] = $this->tenant();
        [, , $foreign] = $this->tenant();
        $usage = $this->createMock(WorkspaceUsageService::class);
        $usage->method('summaryForWorkspace')->willReturn(['voice_cloning_used' => 0, 'voice_cloning_limit' => 1]);
        $this->instance(WorkspaceUsageService::class, $usage);
        $sample = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'audio', 'mime_type' => 'audio/wav', 'storage_url' => 'https://assets.test/voice.wav']);
        $body = ['name' => 'My voice', 'source_asset_id' => $sample->id];
        $this->withToken($key)->postJson('/api/developer/v1/voices/clone', $body)->assertStatus(422);
        $body['consent'] = true;
        $clone = $this->withToken($key)->postJson('/api/developer/v1/voices/clone', $body)->assertCreated()->assertJsonPath('data.voice.status', 'active');
        $id = $clone->json('data.voice.id');
        $profile = \App\Models\VoiceProfile::find($clone->json('data.voice.voice_profile_id'));
        $this->assertNotNull($profile->consent_acknowledged_at);
        $this->assertEquals($user->id, $profile->consent_user_id);
        $this->withToken($key)->postJson('/api/developer/v1/voices/clone', $body)->assertOk()->assertJsonPath('data.voice.id', $id)->assertJsonPath('meta.reused_existing', true);
        $this->assertSame(1, \App\Models\VoiceProfile::count());
        $this->withToken($foreign)->postJson('/api/developer/v1/voices/clone', $body)->assertStatus(422);
        $this->withToken($foreign)->postJson('/api/developer/v1/voices/preview', ['voice_id' => $id])->assertNotFound();
        $this->withToken($foreign)->postJson('/api/developer/v1/voices', ['voice_id' => $id, 'name' => 'Stolen'])->assertNotFound();
        $this->withToken($key)->postJson('/api/developer/v1/voices/preview', ['voice_id' => $id])->assertOk()->assertJsonPath('data.preview_kind', 'source_sample')->assertJsonPath('data.is_generated_clone_preview', false);
        $usage = $this->createMock(WorkspaceUsageService::class);
        $usage->method('summaryForWorkspace')->willReturn(['voice_cloning_used' => 1, 'voice_cloning_limit' => 1]);
        $this->instance(WorkspaceUsageService::class, $usage);
        $other = $sample->replicate(); $other->save();
        $this->withToken($key)->postJson('/api/developer/v1/voices/clone', array_replace($body, ['source_asset_id' => $other->id]))->assertStatus(402)->assertJsonPath('error.code', 'voice_cloning_limit');
        $this->assertSame(1, \App\Models\VoiceProfile::count());
    }

    public function test_save_voice_uses_catalogue_provider_and_reuses_existing_profile(): void
    {
        [$ws, , $key] = $this->tenant();
        \App\Models\VoiceProfile::create(['name' => 'Kore', 'provider' => 'google', 'provider_voice_key' => 'Kore', 'status' => 'active']);
        $body = ['name' => 'Brand narrator', 'voice_id' => 'Kore'];
        $saved = $this->withToken($key)->postJson('/api/developer/v1/voices', $body)->assertOk();
        $profile = \App\Models\VoiceProfile::find($saved->json('data.voice.voice_profile_id'));
        $this->assertSame('google', $profile->provider);
        $this->assertEquals($ws->id, $profile->workspace_id);
        $this->withToken($key)->postJson('/api/developer/v1/voices', $body)->assertOk()->assertJsonPath('data.voice.voice_profile_id', $profile->id);
        $this->assertSame(2, \App\Models\VoiceProfile::count());
    }

    public function test_narration_choices_freeze_transcript_and_invalidate_lipsync(): void
    {
        [$ws, , $key] = $this->tenant();
        [$id, [$sid]] = $this->editableVideo($key, $ws->id);
        $audio = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'audio', 'transcription_status' => 'queued', 'storage_url' => 'https://assets.test/s.wav']);
        Scene::find($sid)->update(['image_generation_settings_json' => ['animation_video_asset_id' => 123, 'spokesperson_consent' => true]]);
        $this->applyEditorChanges($key, $id, [['op' => 'use_narration', 'scene_id' => $sid, 'asset_id' => $audio->id, 'mode' => 'audio_only']])->assertOk()->assertJsonPath('data.failed', 0);
        $this->assertSame('Hook line.', Scene::find($sid)->script_text);
        $this->assertTrue(Scene::find($sid)->image_generation_settings_json['animation_outdated']);
        $this->assertTrue(Scene::find($sid)->voice_settings_json['custom_audio']);
        $revision = \App\Http\Controllers\Api\Developer\V1\EditorController::revision(Project::find($id));
        $changes = [['op' => 'use_narration', 'scene_id' => $sid, 'asset_id' => $audio->id, 'mode' => 'audio_and_script']];
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", compact('revision', 'changes'))->assertStatus(422)->assertJsonPath('error.code', 'transcription_not_ready');
        $audio->update(['transcription_status' => 'completed', 'transcript_text' => 'Approved transcript.']);
        $quote = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", compact('revision', 'changes'))->assertCreated();
        $audio->update(['transcript_text' => 'Later transcription replacement.']);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals/{$quote->json('data.proposal_id')}/apply")->assertOk()->assertJsonPath('data.failed', 0);
        $this->assertSame('Approved transcript.', Scene::find($sid)->script_text);
        $this->assertFalse(Scene::find($sid)->voice_settings_json['is_outdated']);
    }

    public function test_character_update_requires_new_reference_consent_but_allows_removal(): void
    {
        [$ws, , $key] = $this->tenant();
        $character = $this->withToken($key)->postJson('/api/developer/v1/characters', ['name' => 'Presenter'])->assertCreated()->json('data.character.id');
        $image = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'image']);
        $this->withToken($key)->patchJson("/api/developer/v1/characters/{$character}", ['reference_asset_ids' => [$image->id]])->assertStatus(422)->assertJsonPath('error.code', 'consent_required');
        $this->withToken($key)->patchJson("/api/developer/v1/characters/{$character}", ['reference_asset_ids' => [$image->id], 'consent' => true])->assertOk();
        $this->assertNotNull(\App\Models\Character::find($character)->consent_acknowledged_at);
        $this->withToken($key)->patchJson("/api/developer/v1/characters/{$character}", ['name' => 'Renamed'])->assertOk();
        $this->withToken($key)->patchJson("/api/developer/v1/characters/{$character}", ['reference_asset_ids' => []])->assertOk();
        $this->assertNull(\App\Models\Character::find($character)->reference_asset_id);
    }
    public function test_ugc_insufficient_credit_and_ambiguous_request_do_not_dispatch(): void
    {
        foreach (['composed', 'one_shot'] as $mode) {
            [$ws, , $key] = $this->tenant('creator', 0);
            $quote = $this->withToken($key)->postJson('/api/developer/v1/ugc/quotes', ['mode' => $mode, 'format' => 'direct_camera', 'segments' => $this->ugcSegments(), 'consent' => true])->assertCreated();
            $body = ['quote_id' => $quote->json('data.quote_id'), 'idempotency_key' => 'interrupted'];
            $this->withToken($key)->postJson('/api/developer/v1/ugc/videos', $body)->assertStatus(402)->assertJsonPath('error.code', 'insufficient_credits');
            $this->assertSame(0, Project::count());
            ApiQuote::find($body['quote_id'])->update(['consumed_at' => now(), 'idempotency_key' => 'interrupted']);
            $this->withToken($key)->postJson('/api/developer/v1/ugc/videos', $body)->assertStatus(202);
            $this->assertSame(0, Project::count());
        }
        Bus::assertNothingDispatched();
    }

    public function test_ugc_mode_choices_reject_ignored_inputs_and_foreign_products(): void
    {
        [$ws, , $key] = $this->tenant();
        $base = ['mode' => 'one_shot', 'format' => 'direct_camera', 'segments' => $this->ugcSegments(), 'consent' => true];
        foreach ([['voice_key' => 'Kore'], ['aspect_ratio' => '16:9'], ['fidelity' => 'high'], ['variants' => [['segments' => $this->ugcSegments()]]]] as $bad) {
            $this->withToken($key)->postJson('/api/developer/v1/ugc/quotes', $base + $bad)->assertStatus(422)->assertJsonPath('error.code', 'unsupported_mode_setting');
        }
        $this->withToken($key)->postJson('/api/developer/v1/ugc/quotes', $base + ['product_asset_ids' => [99999]])->assertStatus(422)->assertJsonPath('error.code', 'invalid_asset');
        $this->withToken($key)->postJson('/api/developer/v1/ugc/quotes', $base)->assertCreated()->assertJsonPath('data.chosen.voice.type', 'native_speech')->assertJsonPath('data.chosen.aspect_ratio', '9:16');
        $base['mode'] = 'composed';
        $this->withToken($key)->postJson('/api/developer/v1/ugc/quotes', $base + ['voice_key' => 'clone-1'])->assertStatus(422)->assertJsonPath('error.code', 'unsupported_voice');
    }

    public function test_ugc_reference_is_scoped_and_forwarded_to_planning(): void
    {
        [$ws, , $key] = $this->tenant();
        [, , $foreign] = $this->tenant();
        $asset = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'video', 'storage_url' => 'https://example.test/ref.mp4']);
        $reference = ['shape' => 'Hook then demonstration', 'beats' => [['role' => 'hook', 'does' => 'Ask a question', 'start' => 0, 'end' => 3]]];
        $reader = $this->createMock(\App\Services\Ugc\UgcReference::class);
        $reader->expects($this->once())->method('read')->willReturn($reference);
        $this->instance(\App\Services\Ugc\UgcReference::class, $reader);
        $this->withToken($foreign)->postJson('/api/developer/v1/ugc/reference', ['asset_id' => $asset->id])->assertStatus(422);
        $this->withToken($key)->postJson('/api/developer/v1/ugc/reference', ['asset_id' => $asset->id])->assertOk()->assertJsonPath('data.reference.shape', $reference['shape']);
        $planner = $this->createMock(\App\Services\Ugc\UgcShotPlanner::class);
        $planner->expects($this->once())->method('plan')->willReturnCallback(function (...$args) use ($reference) {
            $this->assertContains($reference, $args);
            return ['format' => 'direct_camera', 'segments' => $this->ugcSegments()];
        });
        $this->instance(\App\Services\Ugc\UgcShotPlanner::class, $planner);
        $this->withToken($key)->postJson('/api/developer/v1/ugc/plans', ['script' => 'A standing desk demo', 'format' => 'auto', 'duration_seconds' => 10, 'reference' => $reference])->assertOk();
    }

    public function test_presenter_preview_is_quoted_charged_once_and_replayed(): void
    {
        [$ws, , $key] = $this->tenant();
        $char = \App\Models\Character::create(['workspace_id' => $ws->id, 'name' => 'Presenter', 'description' => 'A warm presenter', 'status' => 'active']);
        $sheet = $this->createMock(\App\Services\Ugc\CharacterAppearanceService::class);
        $sheet->method('text')->willReturn('A warm presenter');
        $this->instance(\App\Services\Ugc\CharacterAppearanceService::class, $sheet);
        $adapter = $this->createMock(\App\Services\Generation\Image\ImageGenerationAdapter::class);
        $adapter->expects($this->once())->method('generate')->willReturn(['image_b64' => base64_encode('image fixture')]);
        $factory = $this->createMock(\App\Services\Generation\Image\ImageAdapterFactory::class);
        $factory->method('generationCost')->willReturn(43);
        $factory->method('resolve')->willReturn($adapter);
        $this->instance(\App\Services\Generation\Image\ImageAdapterFactory::class, $factory);
        $storage = $this->createMock(\App\Services\Media\StorageService::class);
        $storage->method('put')->willReturn('https://example.test/preview.png');
        $this->instance(\App\Services\Media\StorageService::class, $storage);
        $root = "/api/developer/v1/ugc/characters/{$char->id}/preview";
        $this->withToken($key)->postJson($root.'/quotes', ['consent' => false])->assertStatus(422);
        $quote = $this->withToken($key)->postJson($root.'/quotes', ['consent' => true])->assertCreated()->json('data.quote_id');
        $body = ['quote_id' => $quote, 'idempotency_key' => 'preview-1'];
        $result = $this->withToken($key)->postJson($root, $body)->assertOk()->assertJsonPath('data.credits_charged', 43)->assertJsonPath('data.identity_match_guaranteed', false);
        $this->withToken($key)->postJson($root, $body)->assertOk()->assertJsonPath('data.asset_id', $result->json('data.asset_id'));
        $this->assertEquals(457, app(\App\Services\CreditService::class)->balance($ws->id));
        $this->assertSame(1, DB::table('credit_ledger')->where('operation', 'ugc_variant_preview')->count());
    }

    public function test_an_animate_edit_can_ask_for_the_clips_own_sound(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant('creator', 10000);
        [$id, [$sid]] = $this->editableVideo($key, $ws->id);
        $this->applyEditorChanges($key, $id, [['op' => 'animate', 'scene_id' => $sid, 'tier' => 'happywan', 'quality' => '480p', 'duration_seconds' => 5, 'with_sound' => true]])
            ->assertOk()->assertJsonPath('data.applied.0.ok', true);
        $this->assertTrue((bool) data_get(Scene::find($sid)->image_generation_settings_json, 'animation_with_sound'));
        // Priced at the clip's real length (7 s at 22 per 5 s = 31), not rounded to 5 s.
        $this->assertSame(31, \App\Services\Developer\EditOperations::price('animate', Project::find($id), Scene::find($sid), ['tier' => 'happywan', 'quality' => '480p', 'duration_seconds' => 7]));
        Bus::assertDispatched(\App\Jobs\AnimateSceneJob::class, fn ($job) => $job->withSound === true);
    }

    public function test_a_happywan_segment_says_the_scene_voiceover_from_character_sheets(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant('creator', 10000);
        [$id, [$sid]] = $this->editableVideo($key, $ws->id);
        $track = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'audio', 'storage_url' => 'https://example.test/dialogue.mp3', 'mime_type' => 'audio/mpeg', 'duration_seconds' => 13.4]);
        $sheet = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'image', 'storage_url' => 'https://example.test/edmond.png', 'mime_type' => 'image/png']);
        $scene = Scene::find($sid);
        $scene->update(['voice_settings_json' => array_merge((array) $scene->voice_settings_json, ['audio_asset_id' => $track->id, 'custom_audio' => true, 'is_outdated' => false])]);
        $change = ['tier' => 'happywan', 'quality' => '480p', 'image_mode' => 'reference', 'reference_asset_ids' => [$sheet->id], 'speak_voiceover' => true,
            'motion_prompt' => str_repeat('Shot 1, 0.0-6.0 s: Morrel asks. ', 60)];
        // Priced at the voiceover's length, not the 5 s default: 14 s at 22 per 5 s.
        $this->assertSame(62, \App\Services\Developer\EditOperations::price('animate', Project::find($id), Scene::find($sid), $change));
        $this->applyEditorChanges($key, $id, [['op' => 'animate', 'scene_id' => $sid] + $change])
            ->assertOk()->assertJsonPath('data.applied.0.ok', true);
        Bus::assertDispatched(\App\Jobs\AnimateSceneJob::class, fn ($job) => $job->imageMode === 'reference' && $job->referenceAssetIds === [$sheet->id]
            && $job->speakAudioAssetId === $track->id && $job->durationSeconds === 14);
    }

    public function test_a_voice_sample_makes_happywan_say_the_prompts_lines_in_that_voice(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant('creator', 10000);
        [$id, [$sid]] = $this->editableVideo($key, $ws->id);
        $sample = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'audio', 'storage_url' => 'https://example.test/morrel-voice.mp3', 'mime_type' => 'audio/mpeg', 'duration_seconds' => 9.0]);
        $sheet = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'image', 'storage_url' => 'https://example.test/morrel.png', 'mime_type' => 'image/png']);
        $change = ['op' => 'animate', 'scene_id' => $sid, 'tier' => 'happywan', 'quality' => '480p', 'duration_seconds' => 5, 'image_mode' => 'reference',
            'reference_asset_ids' => [$sheet->id], 'voice_sample_asset_id' => $sample->id, 'motion_prompt' => 'Morrel says: "Go home, my boy."'];
        // Priced at the asked length, not the sample's: the sample is only the voice.
        $this->assertSame(22, \App\Services\Developer\EditOperations::price('animate', Project::find($id), Scene::find($sid), $change));
        $this->applyEditorChanges($key, $id, [$change])->assertOk()->assertJsonPath('data.applied.0.ok', true);
        Bus::assertDispatched(\App\Jobs\AnimateSceneJob::class, fn ($job) => $job->speakAudioAssetId === $sample->id && $job->voiceSample === true && $job->durationSeconds === 5);
        $this->assertTrue((bool) data_get(Scene::find($sid)->image_generation_settings_json, 'animation_voice_sample'));
        $this->assertStringContainsString('never say its words', \App\Services\Generation\Video\NativeSpeech::samplePrompt('x'));

        // Two speakers: one sample each, in the order the prompt names them.
        $edmond = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'audio', 'storage_url' => 'https://example.test/edmond-voice.mp3', 'mime_type' => 'audio/mpeg', 'duration_seconds' => 7.0]);
        Scene::query()->whereKey($sid)->update(['image_generation_settings_json' => json_encode([])]);
        $two = array_diff_key($change, ['voice_sample_asset_id' => true]) + ['voice_sample_asset_ids' => [$sample->id, $edmond->id]];
        $this->applyEditorChanges($key, $id, [$two])->assertOk()->assertJsonPath('data.failed', 0);
        Bus::assertDispatched(\App\Jobs\AnimateSceneJob::class, fn ($job) => $job->voiceSampleAssetIds === [$sample->id, $edmond->id] && $job->speakAudioAssetId === $sample->id);
        $this->assertSame([$sample->id, $edmond->id], data_get(Scene::find($sid)->image_generation_settings_json, 'animation_voice_sample_asset_ids'));

        // Not with speak_voiceover, not another workspace's file, not without pictures to follow.
        $other = \App\Models\Asset::create(['workspace_id' => $ws->id + 999, 'asset_type' => 'audio', 'storage_url' => 'https://example.test/x.mp3']);
        Scene::query()->whereKey($sid)->update(['image_generation_settings_json' => json_encode([])]);
        foreach ([['speak_voiceover' => true], ['voice_sample_asset_id' => $other->id], ['image_mode' => 'none', 'reference_asset_ids' => null]] as $bad) {
            $r = $this->applyEditorChanges($key, $id, [array_filter(array_merge($change, $bad), fn ($v) => $v !== null)]);
            $this->assertSame(1, $r->json('data.failed'), json_encode($bad).' '.$r->getContent());
        }
    }

    public function test_happywan_follows_up_to_nine_pictures_and_the_other_models_four(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant('creator', 10000);
        [$id, [$sid]] = $this->editableVideo($key, $ws->id);
        $sheets = collect(range(1, 6))->map(fn ($i) => \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'image', 'storage_url' => "https://example.test/sheet{$i}.png", 'mime_type' => 'image/png'])->id)->all();
        $change = ['op' => 'animate', 'scene_id' => $sid, 'quality' => '480p', 'duration_seconds' => 5, 'image_mode' => 'reference', 'reference_asset_ids' => $sheets, 'motion_prompt' => 'The crew hauls the lines.'];
        $r = $this->applyEditorChanges($key, $id, [$change + ['tier' => 'seedance_25']])->assertOk()->assertJsonPath('data.failed', 1);
        $this->assertStringContainsString('too_many_references', $r->getContent());
        Scene::query()->whereKey($sid)->update(['image_generation_settings_json' => json_encode([])]);
        $this->applyEditorChanges($key, $id, [$change + ['tier' => 'happywan']])->assertOk()->assertJsonPath('data.failed', 0);
        Bus::assertDispatched(\App\Jobs\AnimateSceneJob::class, fn ($job) => $job->referenceAssetIds === $sheets);
    }

    /** A scene script becomes HappyWan segments: line-fit checked, repaired once, prompts in block order with the bible word for word. */
    public function test_a_segment_plan_is_checked_repaired_and_made_into_animated_scenes(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100, 'services.anthropic.key' => 'test']);
        [$ws, , $key] = $this->tenant('creator', 10000);
        [$id] = $this->editableVideo($key, $ws->id);
        $img = fn (string $n) => \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'image', 'storage_url' => "https://example.test/{$n}.png", 'mime_type' => 'image/png'])->id;
        $audio = fn (string $n) => \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'audio', 'storage_url' => "https://example.test/{$n}.mp3", 'mime_type' => 'audio/mpeg', 'duration_seconds' => 9])->id;
        $edmond = \App\Models\Character::query()->create(['workspace_id' => $ws->id, 'name' => 'Edmond', 'description' => '19, dark curly hair, navy sailor jacket', 'status' => 'active', 'reference_asset_id' => $img('edmond')]);
        $morrel = \App\Models\Character::query()->create(['workspace_id' => $ws->id, 'name' => 'Morrel', 'description' => '55, grey whiskers, black top hat', 'status' => 'active', 'reference_asset_id' => $img('morrel')]);
        [$ev, $mv, $crew] = [$audio('edmond-voice'), $audio('morrel-voice'), $img('crew')];

        $shot = fn ($a, $b, $act) => ['start' => $a, 'end' => $b, 'camera' => 'medium shot, eye level, 50mm', 'action' => $act];
        $segment = fn (array $dialogue, array $shots, int $len, array $present = ['Morrel', 'Edmond']) => ['title' => 'On deck', 'situation' => 'Morrel boards the Pharaon', 'present' => $present, 'extras' => ['crew'],
            'space' => 'Morrel screen left, Edmond screen right', 'opening_state' => 'both in place at the rail', 'duration' => $len, 'shots' => $shots, 'dialogue' => $dialogue, 'narration' => null, 'locks' => ['Morrel always screen left']];
        // First answer: a line too fast for its window and a cut inside it. The repair fixes both.
        $bad = ['light' => 'low gold sun from screen right', 'sound' => 'gulls and rigging, no music', 'segments' => [
            $segment([['speaker' => 'Morrel', 'start' => 0.5, 'end' => 2.0, 'text' => 'Edmond, why did you put in at Elba, my boy?']], [$shot(0, 1.5, 'Morrel asks'), $shot(1.5, 8, 'Edmond listens')], 8)]];
        $good = ['light' => 'low gold sun from screen right', 'sound' => 'gulls and rigging, no music', 'segments' => [
            $segment([['speaker' => 'Morrel', 'start' => 0.5, 'end' => 4.2, 'text' => 'Edmond, why did you put in at Elba, my boy?'], ['speaker' => 'Edmond', 'start' => 4.8, 'end' => 7.5, 'text' => 'The captain\'s last order, sir.']],
                [$shot(0, 4.5, '0.5 s Morrel asks his line'), $shot(4.5, 8, '4.8 s Edmond answers')], 8),
            $segment([], [$shot(0, 5, 'The crew hauls the topsails')], 5, ['Edmond']),
        ]];
        $answer = fn (array $plan) => ['content' => [['type' => 'text', 'text' => json_encode($plan)]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 10]];
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($answer($bad))->push($answer($good))]);

        $body = ['script' => 'MORREL: Edmond, why did you put in at Elba, my boy? EDMOND: The captain\'s last order, sir.', 'look' => 'Photorealistic period film, Marseille 1815.',
            'place' => 'the deck of the Pharaon', 'quality' => '480p', 'cast' => [['character_id' => $edmond->id, 'voice_sample_asset_id' => $ev], ['character_id' => $morrel->id, 'voice_sample_asset_id' => $mv]],
            'extras' => [['key' => 'crew', 'asset_id' => $crew, 'text' => 'the Pharaon\'s crew lineup']]];
        // Another workspace's character is refused before any planning.
        $theirs = \App\Models\Character::query()->create(['workspace_id' => $ws->id + 999, 'name' => 'X', 'status' => 'active']);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/segment-plans", ['cast' => [['character_id' => $theirs->id]]] + $body)->assertStatus(422);
        $planId = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/segment-plans", $body)->assertStatus(202)->assertJsonPath('data.status', 'planning')->json('data.plan_id');
        $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/segment-plans/{$planId}")->assertOk()->assertJsonPath('data.status', 'planning');
        Bus::assertDispatched(\App\Jobs\PlanSegmentsJob::class, function ($job) use ($planId, $body) {
            if ($job->planId !== $planId) return false;
            $job->handle(app(\App\Services\Developer\SegmentPlanner::class));
            return true;
        });
        Http::assertSentCount(2);

        $plan = $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/segment-plans/{$planId}")->assertOk()
            ->assertJsonPath('data.status', 'ready')->assertJsonPath('data.line_fit.ok', true)->json('data');
        $this->assertCount(2, $plan['segments']);
        [$one, $two] = $plan['segments'];
        // Speakers in speaking order, each with their own sample; the cast boards and the crew lineup as pictures.
        $this->assertSame([$morrel->reference_asset_id, $edmond->reference_asset_id, $crew], $one['reference_asset_ids']);
        $this->assertSame([$mv, $ev], $one['voice_sample_asset_ids']);
        $p = $one['motion_prompt'];
        $order = ['Situation: Morrel boards the Pharaon. Photorealistic period film, Marseille 1815.', 'References: image 1 is Morrel (55, grey whiskers, black top hat).', 'image 3 is the Pharaon\'s crew lineup: anyone',
            'Voices: audio 1 is Morrel\'s voice, audio 2 is Edmond\'s voice. Speakers in order: first Morrel, second Edmond.', 'Shot mode: 2 shots, hard cut at 4.5 s, total 8.0 s.',
            'Space: the deck of the Pharaon. Morrel screen left', 'Opening state at 0.0 s: both in place at the rail. All subjects are in place; no one enters after this.', 'Shot 1 (0.0-4.5 s): medium shot, eye level, 50mm. 0.5 s Morrel asks his line. Hard cut at 4.5 s.',
            "Dialogue:\n0.5-4.2 s Morrel: \"Edmond, why did you put in at Elba, my boy?\"", 'Light: low gold sun from screen right.', 'Sound: gulls and rigging, no music.', 'Locks: Morrel always screen left.'];
        $at = -1;
        foreach ($order as $part) {
            $pos = strpos($p, $part);
            $this->assertNotFalse($pos, "missing: {$part}\n{$p}");
            $this->assertGreaterThan($at, $pos, "out of order: {$part}");
            $at = $pos;
        }
        // The bible is word for word in every segment; a silent segment says so and takes no voice samples.
        $this->assertStringContainsString('image 1 is Edmond (19, dark curly hair, navy sailor jacket).', $two['motion_prompt']);
        $this->assertStringContainsString('Light: low gold sun from screen right', $two['motion_prompt']);
        $this->assertStringContainsString(\App\Services\Developer\SegmentPlanner::SILENT, $two['motion_prompt']);
        $this->assertSame([], $two['voice_sample_asset_ids']);
        $this->assertSame(CreditService::animationCost('happywan', '480p', 8, true) + CreditService::animationCost('happywan', '480p', 5, true), $plan['credits']);

        // Proposed at the plan's price, applied as two new scenes animating in order at the end of the video.
        $before = Scene::query()->where('project_id', $id)->count();
        $r = $this->applyEditorChanges($key, $id, [['op' => 'add_segments', 'plan_id' => $planId]])->assertOk()->assertJsonPath('data.failed', 0);
        $made = $r->json('data.applied.0.result.segments');
        $this->assertSame(2, $r->json('data.applied.0.result.animating'));
        $scenes = Scene::query()->where('project_id', $id)->orderBy('scene_order')->get();
        $this->assertCount($before + 2, $scenes);
        $this->assertSame([$made[0]['scene_id'], $made[1]['scene_id']], $scenes->slice(-2)->pluck('id')->values()->all());
        Bus::assertDispatched(\App\Jobs\AnimateSceneJob::class, fn ($job) => $job->sceneId === $made[0]['scene_id'] && $job->tier === 'happywan' && $job->durationSeconds === 8
            && $job->voiceSampleAssetIds === [$mv, $ev] && $job->imageMode === 'reference' && $job->motionPrompt === $one['motion_prompt']);
        Bus::assertDispatched(\App\Jobs\AnimateSceneJob::class, fn ($job) => $job->sceneId === $made[1]['scene_id'] && $job->durationSeconds === 5 && $job->speakAudioAssetId === null);
    }

    public function test_line_fit_catches_fast_lines_cuts_inside_lines_overlaps_and_gaps(): void
    {
        $seg = fn (array $over) => array_merge(['index' => 1, 'duration' => 10.0, 'present' => ['Morrel', 'Edmond'], 'extras' => [], 'narration' => null, 'motion_prompt' => 'x', 'voice_sample_asset_ids' => [1, 2],
            'shots' => [['start' => 0, 'end' => 5, 'action' => 'a'], ['start' => 5, 'end' => 10, 'action' => 'b']],
            'dialogue' => [['speaker' => 'Morrel', 'start' => 0.5, 'end' => 4.5, 'text' => 'Edmond, why did you put in at Elba?']]], $over);
        $codes = fn (array $s) => array_column(\App\Services\Developer\LineFit::check([$s], ['morrel', 'edmond'])['issues'], 'code');
        $this->assertSame([], $codes($seg([])));
        $this->assertContains('too_fast', $codes($seg(['dialogue' => [['speaker' => 'Morrel', 'start' => 0.5, 'end' => 1.5, 'text' => 'Edmond, why did you put in at Elba?']]])));
        $this->assertContains('cut_in_line', $codes($seg(['dialogue' => [['speaker' => 'Morrel', 'start' => 3.0, 'end' => 7.0, 'text' => 'Edmond, why Elba?']]])));
        $this->assertContains('overlap', $codes($seg(['dialogue' => [['speaker' => 'Morrel', 'start' => 0.5, 'end' => 4.5, 'text' => 'Why Elba?'], ['speaker' => 'Edmond', 'start' => 4.0, 'end' => 4.9, 'text' => 'Orders.']]])));
        $this->assertContains('outside', $codes($seg(['dialogue' => [['speaker' => 'Edmond', 'start' => 8.0, 'end' => 11.0, 'text' => 'Orders, sir.']]])));
        $this->assertContains('unknown_speaker', $codes($seg(['dialogue' => [['speaker' => 'Fernand', 'start' => 0.5, 'end' => 3.0, 'text' => 'Mercédès!']]])));
        $this->assertContains('shot_gap', $codes($seg(['shots' => [['start' => 0, 'end' => 4, 'action' => 'a'], ['start' => 5, 'end' => 10, 'action' => 'b']]])));
        $this->assertContains('length', $codes($seg(['duration' => 31.0])));
        $this->assertContains('narration_long', $codes($seg(['dialogue' => [], 'narration' => str_repeat('word ', 40)])));
        $this->assertContains('prompt_long', $codes($seg(['motion_prompt' => str_repeat('x', 4001)])));
        $warn = array_column(\App\Services\Developer\LineFit::check([$seg(['voice_sample_asset_ids' => []])], ['morrel', 'edmond'])['warnings'], 'code');
        $this->assertContains('no_voice_sample', $warn);
    }

    public function test_a_plan_that_fails_line_fit_cannot_be_proposed(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant('creator', 10000);
        [$id] = $this->editableVideo($key, $ws->id);
        $plan = ['plan_id' => 'sp_bad', 'project_id' => $id, 'status' => 'ready', 'quality' => '480p', 'segments' => [['index' => 1, 'duration' => 8, 'narration' => null]],
            'line_fit' => ['ok' => false, 'issues' => [['segment' => 1, 'code' => 'too_fast', 'message' => 'Segment 1: too fast']], 'warnings' => []]];
        \Illuminate\Support\Facades\Cache::put(\App\Services\Developer\SegmentPlanner::key($ws->id, 'sp_bad'), $plan, 600);
        $revision = \App\Http\Controllers\Api\Developer\V1\EditorController::revision(Project::findOrFail($id));
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $revision, 'changes' => [['op' => 'add_segments', 'plan_id' => 'sp_bad']]])
            ->assertStatus(422)->assertJsonPath('error.code', 'line_fit_failed');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/proposals", ['revision' => $revision, 'changes' => [['op' => 'add_segments', 'plan_id' => 'sp_nope']]])
            ->assertStatus(404)->assertJsonPath('error.code', 'plan_not_found');

        // A second worker giving up on a long plan does not fail it; a plan that never finishes reads as failed.
        \Illuminate\Support\Facades\Cache::put(\App\Services\Developer\SegmentPlanner::key($ws->id, 'sp_slow'), ['plan_id' => 'sp_slow', 'project_id' => $id, 'status' => 'planning', 'started_at' => now()->toIso8601String()], 3600);
        (new \App\Jobs\PlanSegmentsJob($id, 'sp_slow', []))->failed(new \Illuminate\Queue\MaxAttemptsExceededException('x'));
        $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/segment-plans/sp_slow")->assertJsonPath('data.status', 'planning');
        $this->travel(13)->minutes();
        $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/segment-plans/sp_slow")->assertJsonPath('data.status', 'failed');
    }

    public function test_a_dialogue_track_joins_scenes_lines_in_order_with_their_times(): void
    {
        config(['developer.limits.writes_per_minute' => 100, 'developer.limits.workspace_writes_per_minute' => 100]);
        [$ws, , $key] = $this->tenant('creator', 10000);
        [$id, [$s1, $s2]] = $this->editableVideo($key, $ws->id);
        // Two real voices: a 1 s line and a 1.5 s line, each with quiet at both ends that the track trims.
        $voice = function (float $seconds): string {
            $f = tempnam(sys_get_temp_dir(), 'line').'.wav';
            \Illuminate\Support\Facades\Process::run(['ffmpeg', '-y', '-v', 'error', '-f', 'lavfi', '-i', 'anullsrc=r=24000:cl=mono', '-f', 'lavfi', '-i', "sine=frequency=300:duration={$seconds}:sample_rate=24000",
                '-filter_complex', '[0]atrim=0:0.3[a];[0]atrim=0:0.3[b];[a][1][b]concat=n=3:v=0:a=1', '-c:a', 'pcm_s16le', $f]);

            return tap((string) file_get_contents($f), fn () => @unlink($f));
        };
        $bytes = ['https://b2/one.wav' => $voice(1.0), 'https://b2/two.wav' => $voice(1.5)];
        foreach ([$s1 => 'https://b2/one.wav', $s2 => 'https://b2/two.wav'] as $sid => $url) {
            $a = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'audio', 'storage_url' => $url, 'mime_type' => 'audio/wav']);
            Scene::find($sid)->update(['voice_settings_json' => ['audio_asset_id' => $a->id, 'voice_id' => 'Kore']]);
        }
        $stored = [];
        $storage = \Mockery::mock(\App\Services\Media\StorageService::class)->makePartial();
        $storage->shouldReceive('get')->andReturnUsing(fn ($url) => $bytes[$url] ?? null);
        $storage->shouldReceive('put')->andReturnUsing(function ($path, $body) use (&$stored) { $stored[$path] = $body; return 'b2://'.$path; });
        $this->app->instance(\App\Services\Media\StorageService::class, $storage);

        $this->assertSame(0, \App\Services\Developer\EditOperations::price('use_dialogue', Project::find($id), Scene::find($s1), ['line_scene_ids' => [$s1, $s2]]), 'free');
        $r = $this->applyEditorChanges($key, $id, [['op' => 'use_dialogue', 'scene_id' => $s1, 'line_scene_ids' => [$s1, $s2], 'gap_seconds' => 0.5]])
            ->assertOk()->assertJsonPath('data.failed', 0);
        $track = $r->json('data.applied.0.result.dialogue');
        $this->assertEqualsWithDelta(0.5, $track['lines'][0]['start'], 0.02, 'half a second of room before the first line');
        // Its own 0.3 s of quiet at each end trimmed to a breath (0.05 s), so 1.1 s.
        $this->assertEqualsWithDelta(1.6, $track['lines'][0]['end'], 0.06, 'its own quiet trimmed');
        $this->assertEqualsWithDelta(2.1, $track['lines'][1]['start'], 0.06, 'then the pause');
        $this->assertEqualsWithDelta(3.7, $track['lines'][1]['end'], 0.1);
        $this->assertEqualsWithDelta(4.2, $track['duration_seconds'], 0.1);
        $this->assertSame([$s1, $s2], array_column($track['lines'], 'scene_id'));
        $this->assertSame('Second point.', $track['lines'][1]['text']);
        $scene = Scene::find($s1);
        $this->assertSame($track['asset_id'], (int) $scene->voice_settings_json['audio_asset_id'], 'the track is the scene\'s voiceover');
        $this->assertTrue((bool) $scene->voice_settings_json['custom_audio']);
        $this->assertCount(1, $stored);
        $this->assertStringStartsWith('RIFF', (string) reset($stored));

        // A line whose voice is not made is refused, and nothing changes.
        Scene::find($s2)->update(['voice_settings_json' => ['voice_id' => 'Kore']]);
        $this->applyEditorChanges($key, $id, [['op' => 'use_dialogue', 'scene_id' => $s1, 'line_scene_ids' => [$s2]]])->assertOk()->assertJsonPath('data.failed', 1);
        $this->assertSame($track['asset_id'], (int) Scene::find($s1)->voice_settings_json['audio_asset_id']);
    }

    public function test_spokesperson_waits_for_current_narration(): void
    {
        [$ws, , $key] = $this->tenant();
        [$id, [$sid]] = $this->editableVideo($key, $ws->id);
        $scene = Scene::find($sid);
        $scene->update(['voice_settings_json' => $scene->voice_settings_json + ['is_outdated' => true]]);
        $this->applyEditorChanges($key, $id, [['op' => 'animate', 'scene_id' => $sid, 'tier' => 'spokesperson', 'consent' => true]])->assertOk()->assertJsonPath('data.applied.0.error.code', 'narration_not_ready');
        $this->assertSame(0, DB::table('credit_ledger')->count());
    }
    public function test_ugc_both_modes_return_completed_export_on_replay(): void
    {
        foreach (['composed', 'one_shot'] as $mode) {
            [$ws, , $key] = $this->tenant('creator', 10000);
            $ref = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'image', 'storage_url' => 'https://example.test/ref.png', 'mime_type' => 'image/png']);
            $character = \App\Models\Character::create(['workspace_id' => $ws->id, 'name' => 'Presenter', 'status' => 'active', 'reference_asset_id' => $ref->id]);
            $payload = ['mode' => $mode, 'format' => 'direct_camera', 'segments' => $this->ugcSegments(), 'consent' => true];
            if ($mode === 'composed') $payload += ['character_ids' => [$character->id], 'voice_key' => 'Kore', 'variants' => [['label' => 'Second', 'segments' => $this->ugcSegments()]]];
            $quote = $this->withToken($key)->postJson('/api/developer/v1/ugc/quotes', $payload)->assertCreated();
            $body = ['quote_id' => $quote->json('data.quote_id'), 'idempotency_key' => $mode.'-life'];
            $created = $this->withToken($key)->postJson('/api/developer/v1/ugc/videos', $body)->assertStatus(202);
            $this->assertCount($mode === 'composed' ? 2 : 1, $created->json('data.videos'));
            foreach ($created->json('data.videos') as $video) {
                $id = $video['id'];
                $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/result")->assertStatus(409);
                $project = Project::find($id);
                Project::withoutEvents(fn () => $project->update(['status' => 'ready_for_review']));
                $asset = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'video', 'storage_url' => 'https://example.test/output.mp4']);
                DB::table('export_jobs')->insert(['workspace_id' => $ws->id, 'project_id' => $id, 'status' => 'completed', 'output_asset_id' => $asset->id, 'queued_at' => now(), 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                $this->withToken($key)->getJson("/api/developer/v1/videos/{$id}/result")->assertOk()->assertJsonPath('data.video.status', 'completed');
            }
            $this->withToken($key)->postJson('/api/developer/v1/ugc/videos', $body)->assertOk()->assertJsonPath('data.videos.0.status', 'completed');
        }
    }

    public function test_spokesperson_job_does_not_charge_when_narration_became_stale_after_queueing(): void
    {
        [$ws, , $key] = $this->tenant();
        [$id, [$sid]] = $this->editableVideo($key, $ws->id);
        $scene = Scene::find($sid);
        $scene->update(['voice_settings_json' => $scene->voice_settings_json + ['is_outdated' => true], 'image_generation_settings_json' => ['generation_token' => 'queued-1', 'planned_spokesperson' => true]]);
        \Illuminate\Support\Facades\Event::fake();
        \App\Jobs\GenerateTalkingVideoJob::maybeDispatchForScene($scene);
        Bus::assertNotDispatched(\App\Jobs\GenerateTalkingVideoJob::class);
        $adapter = $this->createMock(\App\Services\Generation\Video\ReplicateFabricAdapter::class);
        $adapter->expects($this->never())->method('start');
        (new \App\Jobs\GenerateTalkingVideoJob($sid, $id, 'queued-1'))->handle($adapter);
        $this->assertSame(0, DB::table('credit_ledger')->count());
        $this->assertFalse(Scene::find($sid)->image_generation_settings_json['animation_in_progress']);
    }
    public function test_spokesperson_finishing_after_audio_change_is_stale_until_rerender(): void
    {
        [$ws, , $key] = $this->tenant('creator', 10000);
        [$id, [$sid]] = $this->editableVideo($key, $ws->id);
        $scene = Scene::find($sid);
        $originalAudio = $scene->voice_settings_json['audio_asset_id'];
        $replacement = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'audio', 'storage_url' => 'https://example.test/new.wav', 'duration_seconds' => 5]);
        $scene->update(['image_generation_settings_json' => ['generation_token' => 'render-1'], 'duration_seconds' => 5]);
        \Illuminate\Support\Facades\Event::fake();
        Http::fake(['https://example.test/result.mp4' => Http::response('video fixture')]);
        $storage = $this->createMock(\App\Services\Media\StorageService::class);
        $storage->method('put')->willReturn('https://example.test/stored.mp4');
        $this->instance(\App\Services\Media\StorageService::class, $storage);
        $adapter = $this->createMock(\App\Services\Generation\Video\ReplicateFabricAdapter::class);
        $adapter->method('start')->willReturn('prediction-1');
        $adapter->method('providerKey')->willReturn('mock');
        $adapter->method('pollUntilDone')->willReturnCallback(function () use ($sid, $replacement) {
            $current = Scene::find($sid);
            $current->update(['voice_settings_json' => array_replace($current->voice_settings_json, ['audio_asset_id' => $replacement->id, 'is_outdated' => false])]);
            return 'https://example.test/result.mp4';
        });
        (new \App\Jobs\GenerateTalkingVideoJob($sid, $id, 'render-1'))->handle($adapter);
        $scene->refresh();
        $this->assertSame($originalAudio, $scene->image_generation_settings_json['animation_source_audio_asset_id']);
        $this->assertTrue($scene->image_generation_settings_json['animation_outdated']);
        $scene->update(['image_generation_settings_json' => array_replace($scene->image_generation_settings_json, ['generation_token' => 'render-2'])]);
        (new \App\Jobs\GenerateTalkingVideoJob($sid, $id, 'render-2'))->handle($adapter);
        $scene->refresh();
        $this->assertEquals($replacement->id, $scene->image_generation_settings_json['animation_source_audio_asset_id']);
        $this->assertFalse($scene->image_generation_settings_json['animation_outdated']);
        $this->assertFalse($scene->image_generation_settings_json['animation_in_progress']);
    }
    public function test_delivery_handoffs_validate_version_without_sending_or_sharing(): void
    {
        [$ws, , $key] = $this->tenant();
        [, , $foreign] = $this->tenant();
        [$id] = $this->editableVideo($key, $ws->id);
        $project = Project::find($id);
        $asset = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'video', 'storage_url' => 'https://example.test/out.mp4']);
        $export = \App\Models\ExportJob::create(['workspace_id' => $ws->id, 'project_id' => $id, 'status' => 'completed', 'output_asset_id' => $asset->id, 'queued_at' => now()]);
        $revision = \App\Http\Controllers\Api\Developer\V1\EditorController::revision($project);
        \Illuminate\Support\Facades\Mail::fake();
        foreach (['public_share', 'approval_request', 'schedule'] as $action) {
            $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/delivery/handoff", ['action' => $action, 'revision' => $revision, 'export_id' => $export->id])
                ->assertOk()->assertJsonPath('data.outcome', 'handoff_required')->assertJsonPath('data.external_action_completed', false)->assertJsonPath('data.reviewed_export_id', $export->id);
        }
        $this->assertNull($project->fresh()->share_token);
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        $body = ['action' => 'schedule', 'revision' => $revision, 'export_id' => $export->id];
        $this->withToken($foreign)->postJson("/api/developer/v1/videos/{$id}/delivery/handoff", $body)->assertNotFound();
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/delivery/handoff", array_replace($body, ['revision' => 'stale']))->assertStatus(409)->assertJsonPath('error.code', 'revision_conflict');
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/delivery/handoff", array_replace($body, ['export_id' => 999999]))->assertStatus(409);
        $export->update(['status' => 'processing']);
        $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/delivery/handoff", $body)->assertStatus(409)->assertJsonPath('error.code', 'not_ready');
    }

    public function test_delivery_preflight_requires_explicit_older_export_acknowledgement_and_role(): void
    {
        [$ws, , $key] = $this->tenant();
        [$id] = $this->editableVideo($key, $ws->id);
        $asset = \App\Models\Asset::create(['workspace_id' => $ws->id, 'asset_type' => 'video', 'storage_url' => 'https://example.test/out.mp4']);
        $export = \App\Models\ExportJob::create(['workspace_id' => $ws->id, 'project_id' => $id, 'status' => 'completed', 'output_asset_id' => $asset->id, 'queued_at' => now()]);
        $new = $export->replicate(); $new->save();
        $body = ['action' => 'approval_request', 'revision' => \App\Http\Controllers\Api\Developer\V1\EditorController::revision(Project::find($id)), 'export_id' => $export->id];
        $route = "/api/developer/v1/videos/{$id}/delivery/handoff";
        $this->withToken($key)->postJson($route, $body)->assertStatus(409)->assertJsonPath('error.code', 'stale_export');
        $this->withToken($key)->postJson($route, $body + ['allow_stale' => true])->assertOk()->assertJsonPath('data.allow_stale', true);
        [, $viewer] = $this->member($ws, User::ROLE_CLIENT_VIEWER);
        $this->withToken($viewer)->postJson($route, $body + ['allow_stale' => true])->assertStatus(403);
    }

    public function test_assistant_scheduler_returns_durable_handoff_not_scheduling_success(): void
    {
        [$ws, , $key] = $this->tenant();
        [$id] = $this->editableVideo($key, $ws->id);
        $cruise = $this->createMock(\App\Services\CruiseControl\CruiseControlService::class);
        $cruise->method('resolve')->willReturn(['reply_to_user' => 'Scheduled!', 'actions' => [['tool' => 'schedule_post', 'params' => [], 'diff_lines' => ['Open scheduler'], 'estimated_cost' => 0, 'confirmation_class' => 'always_prompt', 'affected_section' => 'project']]]);
        $this->instance(\App\Services\CruiseControl\CruiseControlService::class, $cruise);
        $plan = $this->withToken($key)->postJson("/api/developer/v1/videos/{$id}/assistant/plans", ['request' => 'Schedule this tomorrow'])->assertCreated()->assertJsonPath('data.actions.0.execution', 'app_handoff');
        $this->assertStringContainsString('Nothing has been scheduled', $plan->json('data.reply'));
        $url = "/api/developer/v1/videos/{$id}/assistant/plans/{$plan->json('data.plan_id')}/apply";
        $first = $this->withToken($key)->postJson($url)->assertOk()->assertJsonPath('data.applied.0.outcome', 'handoff_required')->assertJsonPath('data.applied.0.navigate.type', 'schedule')->assertJsonPath('data.applied.0.external_action_completed', false);
        $this->withToken($key)->postJson($url)->assertOk()->assertJsonPath('data.applied.0.handoff', $first->json('data.applied.0.handoff'));
        $this->assertSame(0, DB::table('credit_ledger')->count());
    }

    public function test_public_scope_excludes_destructive_and_personal_assistant_settings(): void
    {
        [, , $key] = $this->tenant();
        $this->withToken($key)->getJson('/api/developer/v1/capabilities')->assertOk()->assertJsonPath('data.delivery.external_delivery_via_api', false)->assertJsonPath('data.app_only.0', 'scene_deletion');
        $tools = $this->withToken($key)->getJson('/api/developer/v1/assistant/tools')->assertOk()->json('data.tools');
        $this->assertNotContains('delete_scene', array_column($tools, 'name'));
        $schedule = collect($tools)->firstWhere('name', 'schedule_post');
        $this->assertSame('app_handoff', $schedule['execution']);
    }
}


class OperationAccountingProbeJob implements \Illuminate\Contracts\Queue\ShouldQueue
{
    public function __construct(public int $workspaceId, public bool $child) {}

    public function handle(): void
    {
        if (! app(\App\Services\CreditService::class)->deduct($this->workspaceId, 10, 'queue-probe')) {
            throw new \RuntimeException('Expected a reserved debit.');
        }
        if ($this->child) {
            \Illuminate\Support\Facades\Queue::connection('sync')->push(new self($this->workspaceId, false));
        }
    }
}

class OperationAccountingScenarioJob implements \Illuminate\Contracts\Queue\ShouldQueue
{
    public function __construct(public int $workspaceId, public string $mode) {}

    public function handle(): void
    {
        if ($this->mode === 'throw_before') {
            throw new \RuntimeException('probe: before charge');
        }
        if ($this->mode === 'nested') {
            Bus::dispatchNow(new OperationAccountingNestedCommand);
        }
        if (! app(\App\Services\CreditService::class)->deduct($this->workspaceId, 10, 'queue-probe')) {
            throw new \RuntimeException('Expected a reserved debit.');
        }
        if ($this->mode === 'throw_after') {
            throw new \RuntimeException('probe: after charge');
        }
        if ($this->mode === 'refund_while_sibling_charges') {
            // Another worker's clip in the same operation is charged meanwhile.
            $op = DB::table('api_operations')->where('workspace_id', $this->workspaceId)->first();
            DB::table('api_operations')->where('id', $op->id)->update(['spent_credits' => $op->spent_credits + 5, 'reserved_credits' => $op->reserved_credits - 5]);
            app(\App\Services\CreditService::class)->refund($this->workspaceId, 10, 'queue-probe');
            throw new \RuntimeException('probe: refunded');
        }
    }
}

class RepeatableScenarioJob extends OperationAccountingScenarioJob implements \App\Services\Developer\RepeatableAfterCharge
{
    public function __construct(int $workspaceId) { parent::__construct($workspaceId, 'throw_after'); }
}

class RepeatableBudgetScenarioJob extends OperationAccountingScenarioJob implements \App\Services\Developer\RepeatableAfterCharge
{
    public function __construct(int $workspaceId) { parent::__construct($workspaceId, 'charge'); }

    public function handle(): void
    {
        parent::handle();
        throw new \App\Services\Developer\OperationBudgetExceeded();
    }
}

class OperationAccountingNestedCommand
{
    public function handle(): void {}
}
