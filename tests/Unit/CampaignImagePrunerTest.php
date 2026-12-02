<?php

namespace Tests\Unit;

use App\Models\Newsletter\Campaign;
use App\Services\Newsletter\CampaignImagePruner;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CampaignImagePrunerTest extends TestCase
{
    private function campaign(int $id, array $content, string $html = ''): Campaign
    {
        $c = new Campaign;
        $c->id = $id;
        $c->content = $content;
        $c->html_content = $html;

        return $c;
    }

    private function putAged(string $path, int $ageMinutes): void
    {
        Storage::disk('public')->put($path, 'x');
        touch(Storage::disk('public')->path($path), now()->subMinutes($ageMinutes)->getTimestamp());
    }

    private function pruner(?\Closure $libraryPaths = null, ?\Closure $importDone = null, ?\Closure $everSent = null, ?\Closure $references = null): CampaignImagePruner
    {
        return new CampaignImagePruner(
            libraryPaths: $libraryPaths ?? fn () => [],
            importDone: $importDone ?? fn () => true,
            everSent: $everSent ?? fn () => false,
            references: $references ?? fn () => [],
        );
    }

    public function test_removes_only_old_unreferenced_files_in_the_campaigns_folder(): void
    {
        Storage::fake('public');
        $this->putAged('images/newsletters/campaign-12/used.jpg', 300);
        $this->putAged('images/newsletters/campaign-12/in-html.jpg', 300);
        $this->putAged('images/newsletters/campaign-12/my pic.jpg', 300);
        $this->putAged('images/newsletters/campaign-12/unused.jpg', 300);
        $this->putAged('images/newsletters/campaign-12/just-uploaded.jpg', 5);
        $this->putAged('images/newsletters/campaign-1/other.jpg', 300);
        $this->putAged('images/newsletters/logos/logo.png', 300);

        $c = $this->campaign(12, [['type' => 'image', 'data' => ['src' => 'https://x/storage/images/newsletters/campaign-12/used.jpg']],
            ['type' => 'header', 'data' => ['bgImage' => 'https://x/storage/images/newsletters/campaign-12/my%20pic.jpg']]],
            '<img src="https://x/storage/images/newsletters/campaign-12/in-html.jpg">');

        $deleted = $this->pruner()->prune($c);

        $this->assertSame(['images/newsletters/campaign-12/unused.jpg'], $deleted);
        Storage::disk('public')->assertExists('images/newsletters/campaign-12/used.jpg');
        Storage::disk('public')->assertExists('images/newsletters/campaign-12/in-html.jpg');
        Storage::disk('public')->assertExists('images/newsletters/campaign-12/my pic.jpg');
        Storage::disk('public')->assertExists('images/newsletters/campaign-12/just-uploaded.jpg');
        Storage::disk('public')->assertExists('images/newsletters/campaign-1/other.jpg');
        Storage::disk('public')->assertExists('images/newsletters/logos/logo.png');
    }

    public function test_campaign_1_does_not_keep_files_because_campaign_12_uses_them(): void
    {
        Storage::fake('public');
        $this->putAged('images/newsletters/campaign-1/a.jpg', 300);
        $c = $this->campaign(1, [['type' => 'image', 'data' => ['src' => 'https://x/storage/images/newsletters/campaign-12/a.jpg']]]);
        $this->assertSame(['images/newsletters/campaign-1/a.jpg'], $this->pruner()->prune($c));
    }

    public function test_registered_library_file_is_kept(): void
    {
        Storage::fake('public');
        $this->putAged('images/newsletters/campaign-7/library.jpg', 300);
        $this->putAged('images/newsletters/campaign-7/loose.jpg', 300);
        $c = $this->campaign(7, []);

        $seen = null;
        $deleted = $this->pruner(function (array $paths) use (&$seen) {
            $seen = $paths;

            return ['images/newsletters/campaign-7/library.jpg'];
        })->prune($c);

        $this->assertSame(['images/newsletters/campaign-7/loose.jpg'], $deleted);
        $this->assertContains('images/newsletters/campaign-7/library.jpg', $seen);
        Storage::disk('public')->assertExists('images/newsletters/campaign-7/library.jpg');
    }

    public function test_library_lookup_failure_deletes_nothing(): void
    {
        Storage::fake('public');
        $this->putAged('images/newsletters/campaign-7/a.jpg', 300);
        $deleted = $this->pruner(fn () => throw new \RuntimeException('no table'))->prune($this->campaign(7, []));

        $this->assertSame([], $deleted);
        Storage::disk('public')->assertExists('images/newsletters/campaign-7/a.jpg');
    }

    public function test_nothing_is_pruned_before_the_import_completes(): void
    {
        Storage::fake('public');
        $this->putAged('images/newsletters/campaign-7/a.jpg', 300);
        $deleted = $this->pruner(importDone: fn () => false)->prune($this->campaign(7, []));

        $this->assertSame([], $deleted);
        Storage::disk('public')->assertExists('images/newsletters/campaign-7/a.jpg');
    }

    public function test_default_checks_fail_closed_without_library_tables(): void
    {
        Storage::fake('public');
        $this->putAged('images/newsletters/campaign-7/a.jpg', 300);

        $this->assertSame([], (new CampaignImagePruner)->prune($this->campaign(7, [])));
        Storage::disk('public')->assertExists('images/newsletters/campaign-7/a.jpg');
    }

    public function test_a_campaign_that_was_ever_sent_prunes_nothing(): void
    {
        Storage::fake('public');
        $this->putAged('images/newsletters/campaign-12/agenda.pdf', 300);
        $this->putAged('images/newsletters/campaign-12/old.jpg', 300);
        $seen = null;
        $deleted = $this->pruner(everSent: function (Campaign $c) use (&$seen) {
            $seen = $c->id;

            return true;
        })->prune($this->campaign(12, []));

        $this->assertSame(12, $seen);
        $this->assertSame([], $deleted);
        Storage::disk('public')->assertExists('images/newsletters/campaign-12/agenda.pdf');
        Storage::disk('public')->assertExists('images/newsletters/campaign-12/old.jpg');
    }

    public function test_a_recurring_campaign_with_a_delivered_occurrence_prunes_nothing(): void
    {
        Storage::fake('public');
        $this->putAged('images/newsletters/campaign-12/old.jpg', 300);
        $c = $this->campaign(12, []);
        $c->status = 'active';
        $c->sent_count = 40;

        // default everSent check (MediaUsageTracker::campaignEverSent)
        $deleted = (new CampaignImagePruner(libraryPaths: fn () => [], importDone: fn () => true, references: fn () => []))->prune($c);

        $this->assertSame([], $deleted);
        Storage::disk('public')->assertExists('images/newsletters/campaign-12/old.jpg');
    }

    public function test_a_file_another_campaign_or_template_references_is_kept(): void
    {
        Storage::fake('public');
        $this->putAged('images/newsletters/campaign-12/photo.jpg', 300);
        $this->putAged('images/newsletters/campaign-12/tpl.jpg', 300);
        $this->putAged('images/newsletters/campaign-12/self.jpg', 300);
        $refs = [
            'images/newsletters/campaign-12/photo.jpg' => [['type' => 'campaign', 'id' => 20, 'name' => 'Copy']],
            'images/newsletters/campaign-12/tpl.jpg' => [['type' => 'template', 'id' => 3, 'name' => 'T']],
            // only this campaign itself (for example an old revision of html) does not protect
            'images/newsletters/campaign-12/self.jpg' => [['type' => 'campaign', 'id' => 12, 'name' => 'Me']],
        ];

        $deleted = $this->pruner(references: fn (array $paths) => $refs[$paths[0]] ?? [])->prune($this->campaign(12, []));

        $this->assertSame(['images/newsletters/campaign-12/self.jpg'], $deleted);
        Storage::disk('public')->assertExists('images/newsletters/campaign-12/photo.jpg');
        Storage::disk('public')->assertExists('images/newsletters/campaign-12/tpl.jpg');
    }

    public function test_a_failing_reference_lookup_deletes_nothing(): void
    {
        Storage::fake('public');
        $this->putAged('images/newsletters/campaign-12/a.jpg', 300);
        $this->putAged('images/newsletters/campaign-12/b.jpg', 300);
        $calls = 0;
        $deleted = $this->pruner(references: function () use (&$calls) {
            if (++$calls === 2) {
                throw new \RuntimeException('db down');
            }

            return [];
        })->prune($this->campaign(12, []));

        $this->assertSame([], $deleted);
        Storage::disk('public')->assertExists('images/newsletters/campaign-12/a.jpg');
        Storage::disk('public')->assertExists('images/newsletters/campaign-12/b.jpg');
    }
}
