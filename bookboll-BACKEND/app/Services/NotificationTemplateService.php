<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Marketplace + per-business notification templates (Email / SMS / WhatsApp).
 * Mirrors Supabase platform_settings.notification_templates + admin_users.notification_templates.
 */
class NotificationTemplateService
{
    public const SETTING_KEY = 'notification_templates';

    // Reject untyped sends from old dashboard tabs as well as paused events.
    public static function deliveryEvents(): array
    {
        $keys = [...array_keys(NotificationOutbox::EVENTS), 'hosted_event'];
        if (config('customer_reviews.enabled')) {
            $keys[] = 'review_request';
        }
        return $keys;
    }

    private function visible(?array $templates): ?array
    {
        if (!config('customer_reviews.enabled') && isset($templates['events']['review_request'])) {
            unset($templates['events']['review_request']);
        }
        return $templates;
    }

    // Keep the archived override intact even when an older editor saves a stale copy.
    private function forStorage(array $incoming, ?array $saved): array
    {
        $incoming = $this->visible($incoming);
        if (!config('customer_reviews.enabled') && isset($saved['events']['review_request'])) {
            $incoming['events']['review_request'] = $saved['events']['review_request'];
        }
        return $incoming;
    }

    public function getPlatform()
    {
        return sendSuccess('Notification templates fetched', [
            'templates' => $this->visible($this->readPlatformTemplates()),
            'customer_reviews_enabled' => (bool) config('customer_reviews.enabled'),
            'scope'     => 'platform',
        ]);
    }

    public function savePlatform(Request $request)
    {
        abort_if(\App\Support\BusinessSupport::session(),403);
        if ($request->user() && \App\Support\AccessScope::isPlatform($request->user())) abort_unless(\App\Support\AccessScope::isGlobal($request->user()),403);
        $data = $request->validate([
            'templates' => 'required|array',
            'templates.events' => 'sometimes|array',
            'templates.membership_notice_days' => 'sometimes|integer|in:1,3,7',
            'templates.remind_before_days' => 'sometimes|numeric|in:0.125,0.5,1,2,3',
        ]);

        Setting::updateOrCreate(
            ['key' => self::SETTING_KEY],
            [
                'value'       => json_encode($this->forStorage($data['templates'], $this->readPlatformTemplates())),
                'type'        => 'json',
                'description' => 'Marketplace default notification templates (email/sms/whatsapp)',
                'updated_at'  => now(),
            ]
        );

        return sendSuccess('Notification templates saved', [
            'templates' => $this->visible($data['templates']),
            'customer_reviews_enabled' => (bool) config('customer_reviews.enabled'),
            'scope'     => 'platform',
        ]);
    }

    public function getBusiness(Request $request)
    {
        $business = $this->resolveBusiness($request->user());
        if (! $business) {
            return sendError('No business found for this account.', [], 404);
        }

        return sendSuccess('Business notification templates fetched', [
            'platform'  => $this->visible($this->readPlatformTemplates()),
            'templates' => $this->visible($business->notification_templates),
            'customer_reviews_enabled' => (bool) config('customer_reviews.enabled'),
            'scope'     => 'business',
            'business'  => [
                'id'   => $business->id,
                'name' => $business->name,
            ],
        ]);
    }

    public function saveBusiness(Request $request)
    {
        abort_unless(NotificationTeam::manages($request->user(),\App\Support\Capabilities::MANAGE_WEBSITE),403);
        $business = $this->resolveBusiness($request->user());
        if (! $business) {
            return sendError('No business found for this account.', [], 404);
        }

        $data = $request->validate([
            'templates' => 'required|array',
            'templates.events' => 'sometimes|array',
            'templates.membership_notice_days' => 'sometimes|integer|in:1,3,7',
            'templates.remind_before_days' => 'sometimes|numeric|in:0.125,0.5,1,2,3',
        ]);

        abort_if(\App\Support\BusinessSupport::session(),403,'Exit support mode to change automated delivery.');
        $business->notification_templates = $this->forStorage($data['templates'], $business->notification_templates);
        $business->save();

        return sendSuccess('Business notification templates saved', [
            'templates' => $this->visible($business->notification_templates),
            'customer_reviews_enabled' => (bool) config('customer_reviews.enabled'),
            'scope'     => 'business',
            'business'  => [
                'id'   => $business->id,
                'name' => $business->name,
            ],
        ]);
    }

    public function readPlatformTemplates(): ?array
    {
        $raw = Setting::where('key', self::SETTING_KEY)->value('value');
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Provider owner → their business; team member → owner's business.
     */
    protected function resolveBusiness(?User $user): ?Business
    {
        if (! $user) {
            return null;
        }

        // Membership first, then the legacy owner link — the same answer the
        // rest of the dashboard's scoping gives, so an ownerless business's
        // team reaches its templates.
        return \App\Support\AccessScope::business($user);
    }
}
