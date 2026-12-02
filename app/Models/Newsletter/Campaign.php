<?php

namespace App\Models\Newsletter;

use App\Models\User;
use App\Models\Newsletter\Subscriber;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Services\Newsletter\MediaLibraryState;
use App\Services\Newsletter\MediaUsageTracker;

class Campaign extends Model
{
    use HasFactory;

    protected $table = 'newsletter_campaigns';

    protected $fillable = [
        'name',
        'subject',
        'preview_text',
        'from_name',
        'from_email',
        'reply_to',
        'content',
        'html_content',
        'status',
        'send_type',
        'scheduled_at',
        'sent_at',
        'recurring_config',
        'target_groups',
        'send_to_all',
        'enable_tracking',
        'total_recipients',
        'sent_count',
        'failed_count',
        'template_id',
        'created_by',
        'time_capsule',
        'metadata',
    ];

    protected $casts = [
        'content' => 'array',
        'scheduled_at' => 'datetime',
        'sent_at' => 'datetime',
        'recurring_config' => 'array',
        'target_groups' => 'array',
        'metadata' => 'array',
        'send_to_all' => 'boolean',
        'enable_tracking' => 'boolean',
        'time_capsule' => 'boolean',
        'total_recipients' => 'integer',
        'sent_count' => 'integer',
        'failed_count' => 'integer',
    ];

    /**
     * Set the scheduled_at attribute, ensuring it's stored as UTC in the database
     */
    public function setScheduledAtAttribute($value)
    {
        if ($value) {
            // Parse the incoming value as being in the app's timezone, then convert to UTC for storage
            $this->attributes['scheduled_at'] = \Carbon\Carbon::parse($value, config('app.timezone'))->utc()->format('Y-m-d H:i:s');
        } else {
            $this->attributes['scheduled_at'] = null;
        }
    }

    /**
     * Get the scheduled_at attribute, returning it as UTC for consistent frontend handling
     */
    public function getScheduledAtAttribute($value)
    {
        if ($value) {
            // Return as UTC Carbon instance so frontend can handle timezone conversion
            return \Carbon\Carbon::createFromFormat('Y-m-d H:i:s', $value, 'UTC');
        }
        return null;
    }

/**
     * Get a query builder for the campaign's recipients.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function getRecipientsQuery()
    {
        $query = Subscriber::query()->where('status', 'active');

        // If not sending to all, filter by selected groups, including virtual directory-based group
        if (!$this->send_to_all && !empty($this->target_groups)) {
            $selected = collect($this->target_groups);
            $hasProtected = $selected->contains('protected_dir_team');
            $normalIds = $selected->filter(fn($v) => $v !== 'protected_dir_team')->values()->all();

            $query->where(function ($q) use ($normalIds, $hasProtected) {
                if (!empty($normalIds)) {
                    $q->whereHas('groups', function ($qq) use ($normalIds) {
                        $qq->whereIn('newsletter_subscriber_groups.group_id', $normalIds);
                    });
                }
                if ($hasProtected) {
                    $dirEmails = Team::query()
                        ->whereIn('group_1', ['team', 'leadership'])
                        ->whereNotNull('email')
                        ->pluck('email')
                        ->filter()
                        ->unique()
                        ->values();
                    if (!empty($normalIds)) {
                        $q->orWhereIn('email', $dirEmails);
                    } else {
                        $q->whereIn('email', $dirEmails);
                    }
                }
            });
        }

        return $query;
    }

    /**
     * Compute the list of recipient emails for this campaign.
     * This includes directory members for the protected virtual group
     * regardless of newsletter subscription status.
     *
     * - If send_to_all is true: all active subscriber emails
     * - Else: union of active subscriber emails in selected real groups
     *   and directory emails when protected group selected
     *
     * @return Collection<string>
     */
    public function getRecipientEmails(): Collection
    {
        // Send to all: all active subscribers
        if ($this->send_to_all) {
            return Subscriber::query()
                ->where('status', 'active')
                ->pluck('email')
                ->filter()
                ->unique()
                ->values();
        }

        $selected = collect($this->target_groups ?? []);
        if ($selected->isEmpty()) {
            return collect();
        }

        $hasProtected = $selected->contains('protected_dir_team');
        $normalIds = $selected->filter(fn ($v) => $v !== 'protected_dir_team')
            ->map(fn ($v) => is_numeric($v) ? (int) $v : $v)
            ->values();

        $emails = collect();

        // Active subscriber emails from selected real groups
        if ($normalIds->isNotEmpty()) {
            $groupEmails = Subscriber::query()
                ->where('status', 'active')
                ->whereHas('groups', function ($q) use ($normalIds) {
                    $q->whereIn('newsletter_subscriber_groups.group_id', $normalIds->all());
                })
                ->pluck('email');
            $emails = $emails->merge($groupEmails);
        }

        // Directory emails from protected group
        if ($hasProtected) {
            $emails = $emails->merge($this->getDirectoryProtectedEmails());
        }

        return $emails->filter()->map(fn ($e) => strtolower($e))->unique()->values();
    }

    /**
     * Get the directory emails for the protected virtual group.
     * @return Collection<string>
     */
    protected function getDirectoryProtectedEmails(): Collection
    {
        try {
            return Team::query()
                ->whereIn('group_1', ['team', 'leadership'])
                ->whereNotNull('email')
                ->pluck('email')
                ->filter()
                ->map(fn ($e) => strtolower($e))
                ->unique()
                ->values();
        } catch (\Throwable $e) {
            return collect();
        }
    }

    protected $appends = [
        'open_rate',
        'click_rate',
        'unsubscribe_rate',
        'bounce_rate',
        'last_error',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function analyticsEvents(): HasMany
    {
        return $this->hasMany(AnalyticsEvent::class);
    }

    public function scheduledSends(): HasMany
    {
        return $this->hasMany(ScheduledSend::class)->orderBy('scheduled_at');
    }
    
    public function pendingScheduledSends(): HasMany
    {
        return $this->scheduledSends()
            ->where('status', 'pending')
            ->where('scheduled_at', '>', now());
    }
    
    public function completedScheduledSends(): HasMany
    {
        return $this->scheduledSends()
            ->where('status', 'completed')
            ->orderBy('scheduled_at', 'desc');
    }
    
    /**
     * Check if the campaign is a recurring campaign.
     *
     * @return bool
     */
    public function isRecurring(): bool
    {
        return $this->send_type === 'recurring' && !empty($this->recurring_config);
    }
    
    /**
     * Get the last sent date for a recurring campaign.
     *
     * @return \Carbon\Carbon|null
     */
    public function getLastSentDate()
    {
        $lastSend = $this->scheduledSends()
            ->where('status', 'completed')
            ->orderBy('scheduled_at', 'desc')
            ->first();
            
        return $lastSend ? $lastSend->sent_at : null;
    }
    
    /**
     * Get the next scheduled send date for a recurring campaign.
     *
     * @return \Carbon\Carbon|null
     */
    public function getNextSendDate()
    {
        if (!$this->isRecurring()) {
            return null;
        }
        
        $nextSend = $this->scheduledSends()
            ->where('status', 'pending')
            ->where('scheduled_at', '>', now())
            ->orderBy('scheduled_at')
            ->first();
            
        return $nextSend ? $nextSend->scheduled_at : null;
    }

    public function scopeDraft($query)
    {
        return $query->where('status', 'draft');
    }

    public function scopeScheduled($query)
    {
        return $query->where('status', 'scheduled');
    }

    public function scopeSent($query)
    {
        return $query->where('status', 'sent');
    }

    public function getOpenRateAttribute(): float
    {
        $totalSent = (int) ($this->sent_count ?? $this->total_recipients ?? 0);
        if ($totalSent <= 0) return 0;

        $opens = $this->analyticsEvents()->where('event_type', 'opened')->distinct('subscriber_id')->count();
        return round(($opens / $totalSent) * 100, 2);
    }

    public function getClickRateAttribute(): float
    {
        $totalSent = (int) ($this->sent_count ?? $this->total_recipients ?? 0);
        if ($totalSent <= 0) return 0;

        $clicks = $this->analyticsEvents()->where('event_type', 'clicked')->distinct('subscriber_id')->count();
        return round(($clicks / $totalSent) * 100, 2);
    }

    public function getUnsubscribeRateAttribute(): float
    {
        $totalSent = (int) ($this->sent_count ?? $this->total_recipients ?? 0);
        if ($totalSent <= 0) return 0;

        $unsubscribes = $this->analyticsEvents()->where('event_type', 'unsubscribed')->count();
        return round(($unsubscribes / $totalSent) * 100, 2);
    }

    public function getBounceRateAttribute(): float
    {
        $totalSent = (int) ($this->sent_count ?? $this->total_recipients ?? 0);
        if ($totalSent <= 0) return 0;

        $bounces = $this->analyticsEvents()->where('event_type', 'bounced')->count();
        return round(($bounces / $totalSent) * 100, 2);
    }

    /**
     * Model event hooks
     */
    protected static function booted(): void
    {
        // Image library usage. Never lets a save or send fail.
        static::saved(function (Campaign $campaign) {
            try {
                $tracker = app(MediaUsageTracker::class);
                if ($campaign->wasRecentlyCreated || $campaign->wasChanged(['content', 'html_content', 'name'])) {
                    $tracker->syncCampaign($campaign);
                } elseif ($campaign->wasChanged(['status', 'sent_at', 'sent_count']) && $tracker->campaignEverSent($campaign)) {
                    $tracker->markSent($campaign);
                }
            } catch (\Throwable $e) {
                Log::warning('[MediaUsage] campaign sync after save failed', ['campaign_id' => $campaign->id, 'error' => $e->getMessage()]);
            }
        });

        // Deliveries bump sent_count with increment(), which fires 'updated'
        // but not 'saved', and recurring occurrences never change status. Mark
        // the images sent on the first delivery so they are protected from then on.
        static::updated(function (Campaign $campaign) {
            try {
                if ($campaign->wasChanged('sent_count')
                    && (int) $campaign->getOriginal('sent_count') <= 0
                    && (int) $campaign->sent_count > 0) {
                    app(MediaUsageTracker::class)->markSent($campaign);
                }
            } catch (\Throwable $e) {
                Log::warning('[MediaUsage] mark sent after delivery failed', ['campaign_id' => $campaign->id, 'error' => $e->getMessage()]);
            }
        });

        // Scheduled sends still exist here, so a delivered recurring campaign
        // is recognised and its images stay protected.
        static::deleting(function (Campaign $campaign) {
            try {
                app(MediaUsageTracker::class)->retainIfSent($campaign);
            } catch (\Throwable $e) {
                Log::warning('[MediaUsage] retain before campaign delete failed', ['campaign_id' => $campaign->id, 'error' => $e->getMessage()]);
            }
        });

        static::deleted(function (Campaign $campaign) {
            $tracker = app(MediaUsageTracker::class);
            try {
                $tracker->forget('campaign', (int) $campaign->id);
            } catch (\Throwable $e) {
                Log::warning('[MediaUsage] forget after campaign delete failed', ['campaign_id' => $campaign->id, 'error' => $e->getMessage()]);
            }

            static::cleanUpCampaignFolder($campaign, $tracker);
        });
    }

    /**
     * Delete the campaign's own upload folder (images/newsletters/campaign-{id}),
     * except library-registered files and files other newsletters reference.
     * Fails closed: does nothing until the library import has completed, never
     * deletes files of a campaign that was ever sent, and stops on any error.
     */
    protected static function cleanUpCampaignFolder(Campaign $campaign, MediaUsageTracker $tracker): void
    {
        $disk = Storage::disk('public');
        $folder = "images/newsletters/campaign-{$campaign->id}";

        try {
            if (!$disk->exists($folder)) {
                return;
            }
            if (!MediaLibraryState::importCompleted()) {
                Log::info('[MediaLibrary] campaign folder cleanup skipped: import not completed', ['campaign_id' => $campaign->id]);
                return;
            }
            if ($tracker->campaignEverSent($campaign)) {
                return;
            }

            $files = $disk->allFiles($folder);
            $registered = $files === [] ? [] : Media::query()->wherePaths($files)->pluck('path')->all();
            $candidates = array_values(array_diff($files, $registered));

            $toDelete = [];
            foreach ($candidates as $path) {
                $others = array_filter(
                    $tracker->findReferences([$path]),
                    fn (array $ref) => !($ref['type'] === 'campaign' && (int) $ref['id'] === (int) $campaign->id)
                );
                if ($others === []) {
                    $toDelete[] = $path;
                }
            }

            foreach ($toDelete as $path) {
                $disk->delete($path);
            }

            if ($disk->allFiles($folder) === []) {
                $disk->deleteDirectory($folder);
            }
        } catch (\Throwable $e) {
            Log::warning('[MediaLibrary] campaign folder cleanup failed', ['campaign_id' => $campaign->id, 'folder' => $folder, 'error' => $e->getMessage()]);
        }
    }

    public function canBeSent(): bool
    {
        // For recurring campaigns, we only need the template and subject to be set
        if ($this->send_type === 'recurring') {
            return !empty($this->subject) && !empty($this->html_content);
        }
        
        // For one-time sends, check status and required fields
        return in_array($this->status, ['draft', 'scheduled', 'sending']) && 
               !empty($this->subject) && 
               !empty($this->html_content);
    }
    
    
    /**
     * Cancel all pending scheduled sends for this campaign.
     *
     * @return int Number of cancelled sends
     */
    public function cancelPendingSends(): int
    {
        return $this->scheduledSends()
            ->where('status', 'pending')
            ->where('scheduled_at', '>', now())
            ->update(['status' => 'cancelled']);
    }
    

    /**
     * Mark the campaign as sending if it's in a valid state.
     */
    public function markAsSending(): void
    {
        if (in_array($this->status, ['draft', 'scheduled'])) {
            $this->update(['status' => 'sending']);
        }
    }
    
    /**
     * Mark the campaign as sent with current timestamp.
     * Only updates if current status is 'sending' or 'scheduled'.
     * Does not mark as sent if this is a test send.
     */
    public function markAsSent(): void
    {
        // Check if this is a test send - if so, restore to draft instead
        $metadata = $this->metadata ?? [];
        $isTestSend = $metadata['is_test_send'] ?? false;
        
        if ($isTestSend) {
            \Log::info("Skipping markAsSent for test send, restoring to draft", [
                'campaign_id' => $this->id
            ]);
            
            // Clear test send flag and restore to draft
            $metadata['is_test_send'] = false;
            $this->update([
                'status' => 'draft',
                'metadata' => $metadata
            ]);
            return;
        }
        
        if (in_array($this->status, ['sending', 'scheduled'])) {
            // sent_at doubles as the completion time (there is no completed_at column)
            $this->update([
                'status' => 'sent',
                'sent_at' => $this->sent_at ?? now(),
            ]);
        }
    }
    
    /**
     * Revert the campaign to draft status with an optional reason.
     * Only updates if current status is 'sending' or 'scheduled'.
     *
     * @param string|null $reason Optional reason for reverting to draft
     */
    public function markAsDraft(?string $reason = null): void
    {
        if (in_array($this->status, ['sending', 'scheduled'])) {
            $updates = ['status' => 'draft'];
            if ($reason) {
                // Shown in the campaign's "Error Details" box via getLastErrorAttribute()
                $metadata = $this->metadata ?? [];
                $metadata['last_error'] = [
                    'message' => $reason,
                    'time' => now()->toDateTimeString(),
                ];
                $updates['metadata'] = $metadata;
            }
            $this->update($updates);
        }
    }

    /**
     * Record a send error for the campaign's "Error Details" box.
     *
     * Status is left alone: one subscriber's failed job doesn't fail the whole
     * campaign (other sends may still be in flight), and the campaign page already
     * shows "failed" when a finished campaign has failures and no successful sends.
     */
    public function recordError(\Throwable $e): void
    {
        $metadata = $this->metadata ?? [];
        $metadata['last_error'] = [
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString(),
            'time' => now()->toDateTimeString(),
        ];
        
        $this->update(['metadata' => $metadata]);
    }

    public function getLastErrorAttribute(): ?string
    {
        // First check if we have an error in metadata
        if (isset($this->metadata['last_error'])) {
            $error = $this->metadata['last_error'];
            if (is_array($error)) {
                return $error['message'] ?? 'An error occurred';
            }
            return $error;
        }

        // Fall back to checking failed jobs
        try {
            if (!\Illuminate\Support\Facades\Schema::hasTable('failed_jobs')) {
                return 'Failed jobs table does not exist';
            }

            $failedJob = \Illuminate\Support\Facades\DB::table('failed_jobs')
                ->where('payload', 'like', '%"campaign_id":' . $this->id . '%')
                ->orWhere('payload', 'like', '%"campaign_id":"' . $this->id . '"%')
                ->orderBy('failed_at', 'desc')
                ->first();

            if (!$failedJob) {
                return null;
            }

            $payload = json_decode($failedJob->payload, true);
            if (isset($payload['data']['command'])) {
                $command = unserialize($payload['data']['command']);
                if (isset($command->exception)) {
                    return $command->exception->getMessage();
                }
            }
            
            return $failedJob->exception ?? 'Unknown error occurred';
        } catch (\Exception $e) {
            return 'Error retrieving error details: ' . $e->getMessage();
        }
    }
}
