<?php

namespace Tests\Unit;

use App\Models\Newsletter\Campaign;
use App\Models\Newsletter\Media;
use App\Models\Newsletter\MediaFolder;
use App\Models\Newsletter\MediaUsage;
use App\Models\Newsletter\Template;
use App\Services\Newsletter\MediaUsageTracker;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsNewsletterMediaSchema;
use Tests\TestCase;

class MediaUsageTrackerTest extends TestCase
{
    use BuildsNewsletterMediaSchema;

    private MediaUsageTracker $tracker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createNewsletterBaseTables();
        $this->createMediaTables();
        $this->tracker = new MediaUsageTracker;
    }

    private function media(string $path, ?Media $parent = null): Media
    {
        $m = new Media;
        $m->name = basename($path);
        $m->folder_id = $parent ? null : MediaFolder::defaultFolder()->id;
        $m->parent_id = $parent?->id;
        $m->path = $path;
        $m->mime = 'image/jpeg';
        $m->size = 10;
        $m->source = $parent ? 'derived' : 'upload';
        $m->variant_key = $parent ? sha1($path) : null;
        $m->save();

        return $m;
    }

    private function campaign(array $attrs): Campaign
    {
        $c = new Campaign;
        foreach (array_merge(['name' => 'C', 'status' => 'draft'], $attrs) as $k => $v) {
            $c->{$k} = $v;
        }
        $c->save();

        return $c->fresh();
    }

    private function url(string $path): string
    {
        return 'https://hub.example.edu/storage/'.$path;
    }

    private function rows(string $type, int $id)
    {
        return MediaUsage::query()->where('usable_type', $type)->where('usable_id', $id)->get();
    }

    public function test_parent_and_derived_child_give_one_usage_on_the_parent(): void
    {
        $parent = $this->media('images/newsletters/library/2026-12/a.jpg');
        $child = $this->media('images/newsletters/library/derived/1/abc.jpg', $parent);
        $c = $this->campaign([
            'content' => [['type' => 'image', 'data' => ['src' => $this->url($child->path), 'originalSrc' => $this->url($parent->path)]]],
            'html_content' => '<img src="'.$this->url($child->path).'">',
        ]);

        $this->tracker->syncCampaign($c);

        $rows = $this->rows('campaign', $c->id);
        $this->assertCount(1, $rows);
        $this->assertSame($parent->id, $rows[0]->media_id);
        $this->assertFalse($rows[0]->sent);
        $this->assertSame('C', $rows[0]->usable_name);
    }

    public function test_resync_after_removal_clears_rows_of_an_unsent_campaign(): void
    {
        $m = $this->media('images/newsletters/library/2026-12/a.jpg');
        $c = $this->campaign(['content' => [['data' => ['src' => $this->url($m->path)]]]]);
        $this->tracker->syncCampaign($c);
        $this->assertCount(1, $this->rows('campaign', $c->id));

        $c->content = [['type' => 'text', 'data' => ['html' => 'hi']]];
        $c->name = 'Renamed';
        $c->save();
        $this->tracker->syncCampaign($c);

        $this->assertCount(0, $this->rows('campaign', $c->id));
    }

    public function test_sent_campaign_keeps_rows_after_content_removal(): void
    {
        $m = $this->media('images/newsletters/library/2026-12/a.jpg');
        $c = $this->campaign(['status' => 'sent', 'html_content' => '<img src="'.$this->url($m->path).'">']);
        $this->tracker->syncCampaign($c);
        $this->assertTrue($this->rows('campaign', $c->id)->first()->sent);

        $c->html_content = '<p>no images</p>';
        $c->name = 'New name';
        $c->save();
        $this->tracker->syncCampaign($c);

        $rows = $this->rows('campaign', $c->id);
        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]->sent);
        $this->assertSame('New name', $rows[0]->usable_name);
    }

    public function test_forget_keeps_sent_rows_and_removes_unsent_ones(): void
    {
        $a = $this->media('images/newsletters/library/2026-12/a.jpg');
        $b = $this->media('images/newsletters/library/2026-12/b.jpg');
        $this->tracker->sync('campaign', 7, 'Seven', [$a->path], true);
        $this->tracker->sync('campaign', 7, 'Seven', [$a->path, $b->path], false);
        $this->assertCount(2, $this->rows('campaign', 7));

        $this->tracker->forget('campaign', 7);

        $rows = $this->rows('campaign', 7);
        $this->assertCount(1, $rows);
        $this->assertSame($a->id, $rows[0]->media_id);
        $this->assertTrue($rows[0]->sent);
    }

    public function test_retain_if_sent_uses_scheduled_sends_of_a_recurring_draft(): void
    {
        $m = $this->media('images/newsletters/library/2026-12/a.jpg');
        $c = $this->campaign(['send_type' => 'recurring', 'html_content' => '<img src="'.$this->url($m->path).'">']);
        $this->tracker->syncCampaign($c);
        $this->assertFalse($this->rows('campaign', $c->id)->first()->sent);

        DB::table('newsletter_scheduled_sends')->insert(['campaign_id' => $c->id, 'status' => 'sent', 'sent_at' => now()]);
        $this->assertTrue($this->tracker->campaignEverSent($c));

        $this->tracker->retainIfSent($c);
        $this->assertTrue($this->rows('campaign', $c->id)->first()->sent);

        $this->tracker->forget('campaign', $c->id);
        $this->assertCount(1, $this->rows('campaign', $c->id));
    }

    public function test_campaign_ever_sent_signals(): void
    {
        $this->assertFalse($this->tracker->campaignEverSent((object) ['id' => 99, 'status' => 'draft', 'sent_at' => null, 'sent_count' => 0]));
        $this->assertTrue($this->tracker->campaignEverSent((object) ['id' => 99, 'status' => 'sending']));
        $this->assertTrue($this->tracker->campaignEverSent((object) ['id' => 99, 'status' => 'draft', 'sent_at' => now()]));
        $this->assertTrue($this->tracker->campaignEverSent((object) ['id' => 99, 'status' => 'draft', 'sent_count' => 3]));
    }

    public function test_template_usage(): void
    {
        $m = $this->media('images/newsletters/library/2026-12/a.jpg');
        $t = new Template;
        $t->name = 'Weekly';
        $t->content = [['data' => ['src' => $this->url($m->path)]]];
        $t->save();

        $this->tracker->syncTemplate($t);

        $rows = $this->rows('template', $t->id);
        $this->assertCount(1, $rows);
        $this->assertSame('Weekly', $rows[0]->usable_name);
    }

    public function test_find_references_matches_escaped_json_from_the_array_cast(): void
    {
        $path = 'images/newsletters/campaign-4/team.jpg';
        $c = $this->campaign(['name' => 'Spring', 'content' => [['data' => ['src' => $this->url($path)]]], 'html_content' => '']);
        $raw = DB::table('newsletter_campaigns')->where('id', $c->id)->value('content');
        $this->assertStringContainsString('\/', $raw, 'array cast stores escaped slashes');

        $t = new Template;
        $t->name = 'Tpl';
        $t->html_content = '<img src="/storage/'.$path.'">';
        $t->save();

        $refs = $this->tracker->findReferences([$path]);
        usort($refs, fn ($a, $b) => strcmp($a['type'], $b['type']));
        $this->assertSame([
            ['type' => 'campaign', 'id' => $c->id, 'name' => 'Spring'],
            ['type' => 'template', 'id' => $t->id, 'name' => 'Tpl'],
        ], $refs);

        $this->assertSame([], $this->tracker->findReferences(['images/newsletters/campaign-4/other.jpg']));
    }

    public function test_find_references_matches_url_encoded_paths(): void
    {
        $c = $this->campaign(['html_content' => '<img src="https://x/storage/images/newsletters/campaign-4/my%20pic.jpg">']);
        $this->assertSame([['type' => 'campaign', 'id' => $c->id, 'name' => 'C']], $this->tracker->findReferences(['images/newsletters/campaign-4/my pic.jpg']));
    }

    public function test_find_references_does_not_treat_percent_or_underscore_as_wildcards(): void
    {
        $this->campaign(['html_content' => '<img src="/storage/images/newsletters/campaign-4/aXb.jpg"><img src="/storage/images/newsletters/campaign-4/100ab.jpg">']);

        $this->assertSame([], $this->tracker->findReferences(['images/newsletters/campaign-4/a_b.jpg']));
        $this->assertSame([], $this->tracker->findReferences(['images/newsletters/campaign-4/100%ab.jpg']));
    }
}
