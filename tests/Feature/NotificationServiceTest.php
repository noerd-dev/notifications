<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification as LaravelNotification;
use Illuminate\Support\Facades\Event;
use Noerd\Models\NoerdUser;
use Noerd\Models\Tenant;
use NoerdNotifications\Channels\NoerdChannel;
use NoerdNotifications\Events\NotificationSent;
use NoerdNotifications\Models\Notification;
use NoerdNotifications\Services\NotificationService;
use NoerdNotifications\Support\NoerdMessage;
use NoerdNotifications\Support\NotificationTarget;

uses(NoerdNotifications\Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = NoerdUser::factory()->create();
    $this->tenant = Tenant::factory()->create();
    $this->otherTenant = Tenant::factory()->create();
    $this->service = app(NotificationService::class);
});

it('stores a notification for the user in the tenant', function (): void {
    $notification = $this->service->send(
        userId: $this->user->id,
        tenantId: $this->tenant->id,
        title: 'Zz done',
        body: 'Zz body',
        target: new NotificationTarget(route: 'zz.record', component: 'zz-record', arguments: ['modelId' => 7]),
        level: 'success',
        icon: 'sparkles',
        type: 'zz.done',
    );

    expect($notification->tenant_id)->toBe($this->tenant->id)
        ->and($notification->isFor($this->user))->toBeTrue()
        ->and($notification->isUnread())->toBeTrue()
        ->and($notification->notificationTarget()->arguments)->toBe(['modelId' => 7])
        ->and($notification->notificationTarget()->route)->toBe('zz.record');
});

it('falls back to info for an unknown level and stores no empty target', function (): void {
    $notification = $this->service->send($this->user->id, $this->tenant->id, 'Zz', level: 'shouting', target: new NotificationTarget());

    expect($notification->level)->toBe('info')
        ->and($notification->target)->toBeNull();
});

it('counts and marks read only within the user and tenant', function (): void {
    $other = NoerdUser::factory()->create();
    $this->service->send($this->user->id, $this->tenant->id, 'Zz 1');
    $this->service->send($this->user->id, $this->tenant->id, 'Zz 2');
    $this->service->send($this->user->id, $this->otherTenant->id, 'Zz other tenant');
    $this->service->send($other->id, $this->tenant->id, 'Zz other user');

    expect($this->service->unreadCount($this->user->id, $this->tenant->id))->toBe(2);

    $this->service->markAllAsRead($this->user->id, $this->tenant->id);

    expect($this->service->unreadCount($this->user->id, $this->tenant->id))->toBe(0)
        ->and($this->service->unreadCount($this->user->id, $this->otherTenant->id))->toBe(1)
        ->and($this->service->unreadCount($other->id, $this->tenant->id))->toBe(1);
});

it('prunes only notifications read longer ago than the retention', function (): void {
    $readLongAgo = Notification::factory()->recipient($this->user->id)->create(['tenant_id' => $this->tenant->id, 'read_at' => now()->subDays(100)]);
    $readRecently = Notification::factory()->recipient($this->user->id)->create(['tenant_id' => $this->tenant->id, 'read_at' => now()->subDay()]);
    $oldButUnread = Notification::factory()->recipient($this->user->id)->create(['tenant_id' => $this->tenant->id, 'created_at' => now()->subDays(200)]);

    $this->artisan('notifications:prune', ['--days' => 90])->assertExitCode(0);

    expect(Notification::withoutGlobalScopes()->pluck('id')->sort()->values()->all())
        ->toBe(collect([$readRecently->id, $oldButUnread->id])->sort()->values()->all())
        ->and(Notification::withoutGlobalScopes()->find($readLongAgo->id))->toBeNull();
});

it('stores a Laravel notification sent through the NoerdChannel', function (): void {
    $this->user->selected_tenant_id = $this->tenant->id;

    $this->user->notify(new class extends LaravelNotification {
        public function via(object $notifiable): array
        {
            return [NoerdChannel::class];
        }

        public function toNoerd(object $notifiable): NoerdMessage
        {
            return new NoerdMessage(title: 'Zz via channel', level: 'warning', target: new NotificationTarget(url: '/zz'));
        }
    });

    $notification = Notification::withoutGlobalScopes()->sole();

    expect($notification->title)->toBe('Zz via channel')
        ->and($notification->tenant_id)->toBe($this->tenant->id)
        ->and($notification->isFor($this->user))->toBeTrue()
        ->and($notification->notificationTarget()->url)->toBe('/zz');
});

it('keeps a known icon and drops an unknown one', function (): void {
    $known = $this->service->send($this->user->id, $this->tenant->id, 'Zz', icon: 'sparkles');
    $unknown = $this->service->send($this->user->id, $this->tenant->id, 'Zz', icon: 'zz-no-such-icon');

    expect($known->icon)->toBe('sparkles')
        ->and($unknown->icon)->toBeNull();
});

it('fires an event after the notification was stored', function (): void {
    Event::fake([NotificationSent::class]);

    $notification = $this->service->send($this->user->id, $this->tenant->id, 'Zz event');

    Event::assertDispatched(NotificationSent::class, fn(NotificationSent $event): bool => $event->notification->is($notification));
});

it('stores nothing through the NoerdChannel for a user without a tenant', function (): void {
    $this->user->selected_tenant_id = null;

    $this->user->notify(new class extends LaravelNotification {
        public function via(object $notifiable): array
        {
            return [NoerdChannel::class];
        }

        public function toNoerd(object $notifiable): NoerdMessage
        {
            return new NoerdMessage(title: 'Zz nowhere');
        }
    });

    expect(Notification::withoutGlobalScopes()->count())->toBe(0);
});

it('takes the tenant from the message before the notifiable', function (): void {
    $this->user->selected_tenant_id = $this->tenant->id;
    $otherTenant = $this->otherTenant;

    $this->user->notify(new class ($otherTenant->id) extends LaravelNotification {
        public function __construct(private readonly int $tenantId) {}

        public function via(object $notifiable): array
        {
            return [NoerdChannel::class];
        }

        public function toNoerd(object $notifiable): NoerdMessage
        {
            return new NoerdMessage(title: 'Zz explicit tenant', tenantId: $this->tenantId);
        }
    });

    expect(Notification::withoutGlobalScopes()->sole()->tenant_id)->toBe($otherTenant->id);
});

it('registers the install, update and prune commands', function (): void {
    expect(Artisan::all())
        ->toHaveKey('noerd:install-notifications')
        ->toHaveKey('noerd:update-notifications')
        ->toHaveKey('notifications:prune');
});

it('stores a notification for any other model as recipient', function (): void {
    $tenant = $this->tenant;

    $notification = $this->service->send(userId: null, tenantId: $tenant->id, title: 'Zz to a tenant', notifiable: $tenant);

    expect($notification->isFor($tenant))->toBeTrue()
        ->and($notification->isFor($this->user))->toBeFalse()
        ->and($this->service->unreadCount($tenant, $tenant->id))->toBe(1)
        ->and($this->service->unreadCount($this->user->id, $tenant->id))->toBe(0);
});

it('rejects a notification without or with two recipients', function (): void {
    expect(fn() => $this->service->send(userId: null, tenantId: $this->tenant->id, title: 'Zz nobody'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => $this->service->send(userId: $this->user->id, tenantId: $this->tenant->id, title: 'Zz both', notifiable: $this->tenant))
        ->toThrow(InvalidArgumentException::class);
});

it('deletes the notifications of a deleted user', function (): void {
    $this->service->send($this->user->id, $this->tenant->id, 'Zz gone with the user');
    $keep = $this->service->send(NoerdUser::factory()->create()->id, $this->tenant->id, 'Zz stays');

    $this->user->delete();

    expect(Notification::withoutGlobalScopes()->pluck('id')->all())->toBe([$keep->id]);
});

it('keeps the history of a recipient across the given tenants', function (): void {
    $third = Tenant::factory()->create();
    $here = $this->service->send($this->user->id, $this->tenant->id, 'Zz here');
    $there = $this->service->send($this->user->id, $this->otherTenant->id, 'Zz there');
    $this->service->send($this->user->id, $third->id, 'Zz outside');
    $this->service->send(NoerdUser::factory()->create()->id, $this->tenant->id, 'Zz someone else');

    $tenantIds = [$this->tenant->id, $this->otherTenant->id];

    expect($this->service->latestAcrossTenants($this->user->id, $tenantIds)->pluck('id')->all())->toBe([$there->id, $here->id])
        ->and($this->service->unreadCountAcrossTenants($this->user, $tenantIds))->toBe(2)
        ->and($this->service->unreadCountByTenant($this->user->id, $tenantIds))->toBe([$this->tenant->id => 1, $this->otherTenant->id => 1]);

    expect($this->service->markIdsAsRead($this->user->id, [$this->tenant->id], [$here->id, $there->id]))->toBe(1)
        ->and($this->service->markAllAsReadAcrossTenants($this->user->id, $tenantIds))->toBe(1)
        ->and($this->service->unreadCountAcrossTenants($this->user->id, [$third->id]))->toBe(1);
});

it('opens a target as a relative url only when it is safe', function (): void {
    expect((new NotificationTarget(url: '/zz-page'))->relativeUrl())->toBe('/zz-page')
        ->and((new NotificationTarget(url: '//evil.example'))->relativeUrl())->toBeNull()
        ->and((new NotificationTarget(url: 'https://evil.example'))->relativeUrl())->toBeNull()
        ->and((new NotificationTarget(route: 'zz.unknown', component: 'zz-record'))->relativeUrl())->toBeNull();
});
