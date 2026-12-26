<?php

namespace Tests\Feature\Dispatch;

/** GET /api/incidents/{incident}/smart-responder-recommendations, with Gemini switched off. Advice only. */
class SmartRecommendationTest extends DispatchTestCase
{
    public function test_it_ranks_only_free_responders_and_asks_nobody(): void
    {
        $this->assigned($this->incident(['status' => 'on_scene']), $this->responder(), 'on_scene');
        $this->delivery($this->responder());
        $this->takeOffline($this->responder());
        $free = $this->responder();
        $incident = $this->incident();

        $recommended = $this->as($this->user('admin'))
            ->getJson("/api/incidents/{$incident->id}/smart-responder-recommendations")
            ->assertOk()->json('recommendations.*.responder_id');

        $this->assertSame([$free->id], $recommended);
        $this->assertSame(0, $incident->offers()->count());
        $this->assertNotAssigned($incident, $free);
    }

    public function test_the_responders_shared_location_counts(): void
    {
        $responder = $this->responder();
        $this->as($responder)->postJson('/api/presence/heartbeat', ['latitude' => 14.5898, 'longitude' => 120.9816])->assertOk();

        $this->as($this->user('admin'))
            ->getJson("/api/incidents/{$this->incident()->id}/smart-responder-recommendations")
            ->assertOk()
            ->assertJsonPath('recommendations.0.distance_km', 0)
            ->assertJsonPath('recommendations.0.scores.distance', 100);
    }
}
