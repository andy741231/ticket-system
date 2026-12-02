<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring campaigns send to the same subscriber once per occurrence, which the
 * old unique (campaign_id, subscriber_id) index made impossible. Replace it with
 * one that also covers scheduled_at, so each occurrence gets its own row while
 * duplicate rows within one occurrence are still rejected.
 *
 * One-time campaigns still send at most once per subscriber: SendCampaign skips
 * subscribers that already have a send for the campaign.
 *
 * Also adds 'active' to newsletter_campaigns.status: recurring campaigns are
 * created with that status, which the MySQL enum rejected.
 */
return new class extends Migration
{
    private const OLD_INDEX = 'newsletter_scheduled_sends_campaign_id_subscriber_id_unique';

    private const NEW_INDEX = 'newsletter_scheduled_sends_campaign_subscriber_occurrence_unique';

    private const CAMPAIGN_STATUSES = ['draft', 'scheduled', 'sending', 'sent', 'paused', 'cancelled'];

    public function up(): void
    {
        $this->setCampaignStatuses([...self::CAMPAIGN_STATUSES, 'active']);

        Schema::table('newsletter_scheduled_sends', function (Blueprint $table) {
            if (! Schema::hasIndex('newsletter_scheduled_sends', self::NEW_INDEX)) {
                $table->unique(['campaign_id', 'subscriber_id', 'scheduled_at'], self::NEW_INDEX);
            }
        });

        // Dropped after the new index exists so the campaign_id foreign key is
        // never left without a usable index (MySQL refuses that drop).
        Schema::table('newsletter_scheduled_sends', function (Blueprint $table) {
            if (Schema::hasIndex('newsletter_scheduled_sends', self::OLD_INDEX)) {
                $table->dropUnique(self::OLD_INDEX);
            }
        });
    }

    public function down(): void
    {
        // Recurring campaigns can't keep a status the old enum lacks; pause them.
        DB::table('newsletter_campaigns')->where('status', 'active')->update(['status' => 'paused']);
        $this->setCampaignStatuses(self::CAMPAIGN_STATUSES);

        // Fails if recurring occurrences already created several rows for one
        // subscriber; remove those rows first to roll back.
        Schema::table('newsletter_scheduled_sends', function (Blueprint $table) {
            if (! Schema::hasIndex('newsletter_scheduled_sends', self::OLD_INDEX)) {
                $table->unique(['campaign_id', 'subscriber_id'], self::OLD_INDEX);
            }
        });

        Schema::table('newsletter_scheduled_sends', function (Blueprint $table) {
            if (Schema::hasIndex('newsletter_scheduled_sends', self::NEW_INDEX)) {
                $table->dropUnique(self::NEW_INDEX);
            }
        });
    }

    /**
     * The status column is a MySQL enum, which MODIFY COLUMN can widen in place.
     * Only MySQL/MariaDB are supported here; no test in this repo runs the real
     * migrations (the newsletter tests build their own tables).
     */
    private function setCampaignStatuses(array $statuses): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $values = implode(', ', array_map(fn ($s) => "'{$s}'", $statuses));
        DB::statement("ALTER TABLE newsletter_campaigns MODIFY COLUMN status ENUM({$values}) NOT NULL DEFAULT 'draft'");
    }
};
