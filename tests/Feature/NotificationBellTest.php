<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Component;
use Livewire\Livewire;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdUser;
use Noerd\Models\Tenant;
use Noerd\Services\ComponentSlotsRegistry;
use NoerdNotifications\Models\Notification;
use NoerdNotifications\Providers\NoerdNotificationsServiceProvider;
use NoerdNotifications\Services\NotificationService;
use NoerdNotifications\Support\NotificationTarget;

uses(NoerdNotifications\Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = NoerdUser::factory()->create();
    $this->tenant = Tenant::factory()->create();
    $this->user->tenants()->attach($this->tenant->id);
    TenantHelper::setSelectedTenantId($this->tenant->id);
    $this->actingAs($this->user);
    $this->service = app(NotificationService::class);
});

it('is registered in the top bar', function (): void {
    expect(app(ComponentSlotsRegistry::class)->get(ComponentSlotsRegistry::TOP_BAR))->toContain(NoerdNotificationsServiceProvider::BELL_COMPONENT);
});

it('shows a badge with the number of unread notifications', function (): void {
    $this->service->send($this->user->id, $this->tenant->id, 'Zz first');
    $this->service->send($this->user->id, $this->tenant->id, 'Zz second');
    $this->service->send($this->user->id, Tenant::factory()->create()->id, 'Zz other tenant');

    Livewire::test('notifications::notification-bell')
        ->assertSeeHtml('data-unread-badge')
        ->assertViewHas('unreadCount', 2)
        ->assertSee('Zz second')
        ->assertDontSee('Zz other tenant');
});

it('shows no badge without unread notifications', function (): void {
    Livewire::test('notifications::notification-bell')
        ->assertDontSeeHtml('data-unread-badge')
        ->assertViewHas('unreadCount', 0);
});

it('clears the badge when everything is marked as read', function (): void {
    $this->service->send($this->user->id, $this->tenant->id, 'Zz first');

    Livewire::test('notifications::notification-bell')
        ->call('markAllAsRead')
        ->assertViewHas('unreadCount', 0)
        ->assertDontSeeHtml('data-unread-badge');
});

it('marks a notification read and opens its record target', function (): void {
    Livewire::component('zz-notification-record', new class extends Component {
        public ?int $modelId = null;

        public function render(): string
        {
            return '<div>zz record</div>';
        }
    });
    registerTestLivewireRoute('zz-notification-record/{modelId}', 'zz-notification-record', 'zz.notification-record');

    $notification = $this->service->send(
        $this->user->id,
        $this->tenant->id,
        'Zz done',
        target: new NotificationTarget(route: 'zz.notification-record', component: 'zz-notification-record', arguments: ['modelId' => 5]),
    );

    Livewire::test('notifications::notification-bell')
        ->call('openNotification', $notification->id)
        ->assertDispatched('noerdModal');

    expect($notification->refresh()->isUnread())->toBeFalse();
});

it('navigates to a page target', function (): void {
    $notification = $this->service->send($this->user->id, $this->tenant->id, 'Zz failed', target: new NotificationTarget(url: '/zz-page'));

    Livewire::test('notifications::notification-bell')
        ->call('openNotification', $notification->id)
        ->assertRedirect('/zz-page');
});

it('renders a fallback icon for a stored icon name that does not exist', function (): void {
    Notification::factory()->recipient($this->user->id)->create(['tenant_id' => $this->tenant->id, 'title' => 'Zz broken icon', 'icon' => 'zz-no-such-icon']);

    Livewire::test('notifications::notification-bell')
        ->assertOk()
        ->assertSee('Zz broken icon');
});

it('does not open a notification of another user', function (): void {
    $foreign = $this->service->send(NoerdUser::factory()->create()->id, $this->tenant->id, 'Zz foreign');

    Livewire::test('notifications::notification-bell')
        ->call('openNotification', $foreign->id)
        ->assertStatus(404);

    expect(Notification::withoutGlobalScopes()->find($foreign->id)->isUnread())->toBeTrue();
});

it('shows the notifications of every tenant the person works in', function (): void {
    $second = Tenant::factory()->create(['name' => 'Zz Second Tenant']);
    $this->user->tenants()->attach($second->id);
    $foreignTenant = Tenant::factory()->create();

    $this->service->send($this->user->id, $this->tenant->id, 'Zz here');
    $this->service->send($this->user->id, $second->id, 'Zz there');
    $this->service->send($this->user->id, $foreignTenant->id, 'Zz no member');
    $this->service->send(NoerdUser::factory()->create()->id, $second->id, 'Zz someone else');

    Livewire::test('notifications::notification-bell')
        ->assertViewHas('unreadCount', 2)
        ->assertSee('Zz here')
        ->assertSee('Zz there')
        ->assertSee('Zz Second Tenant')
        ->assertDontSee('Zz no member')
        ->assertDontSee('Zz someone else');
});

it('marks the notifications of every tenant as read', function (): void {
    $second = Tenant::factory()->create();
    $this->user->tenants()->attach($second->id);

    $here = $this->service->send($this->user->id, $this->tenant->id, 'Zz here');
    $there = $this->service->send($this->user->id, $second->id, 'Zz there');

    Livewire::test('notifications::notification-bell')
        ->call('markAllAsRead')
        ->assertViewHas('unreadCount', 0);

    expect($here->refresh()->isUnread())->toBeFalse()
        ->and(Notification::withoutGlobalScopes()->find($there->id)->isUnread())->toBeFalse();
});

it('never switches the tenant for a notification of another tenant, it offers the switch', function (): void {
    $second = Tenant::factory()->create();
    $this->user->tenants()->attach($second->id);

    $notification = $this->service->send(
        $this->user->id,
        $second->id,
        'Zz elsewhere',
        target: new NotificationTarget(route: 'zz.notification-record', component: 'zz-notification-record', arguments: ['modelId' => 7]),
    );

    Livewire::test('notifications::notification-bell')
        ->call('openNotification', $notification->id)
        ->assertDispatched('noerdModal', fn(string $event, array $params): bool => ($params[0]['modalComponent'] ?? $params['modalComponent'] ?? null) === 'notifications::tenant-switch-notice')
        ->assertNoRedirect();

    expect(TenantHelper::getSelectedTenantId())->toBe($this->tenant->id)
        ->and(Notification::withoutGlobalScopes()->find($notification->id)->isUnread())->toBeFalse();
});

it('switches the tenant only on the click in the notice and opens the record as a page', function (): void {
    Livewire::component('zz-notification-record', new class extends Component {
        public ?int $modelId = null;

        public function render(): string
        {
            return '<div>zz record</div>';
        }
    });
    registerTestLivewireRoute('zz-notification-record/{modelId}', 'zz-notification-record', 'zz.notification-record');

    $second = Tenant::factory()->create(['name' => 'Zz Second Tenant']);
    $this->user->tenants()->attach($second->id);

    $notification = $this->service->send(
        $this->user->id,
        $second->id,
        'Zz elsewhere',
        target: new NotificationTarget(route: 'zz.notification-record', component: 'zz-notification-record', arguments: ['modelId' => 7]),
    );

    $notice = Livewire::test('notifications::tenant-switch-notice', ['notificationId' => $notification->id])
        ->assertSee('Zz Second Tenant');

    expect(TenantHelper::getSelectedTenantId())->toBe($this->tenant->id);

    $notice->call('switchTenant')->assertRedirect('/zz-notification-record/7');

    expect(TenantHelper::getSelectedTenantId())->toBe($second->id);
});

it('does not open the notice for a notification of someone else', function (): void {
    $second = Tenant::factory()->create();
    $this->user->tenants()->attach($second->id);
    $foreign = $this->service->send(NoerdUser::factory()->create()->id, $second->id, 'Zz foreign');

    Livewire::test('notifications::tenant-switch-notice', ['notificationId' => $foreign->id])
        ->assertStatus(404);

    expect(TenantHelper::getSelectedTenantId())->toBe($this->tenant->id);
});

it('shows the tenant of each notification only to a person with several tenants', function (): void {
    $this->service->send($this->user->id, $this->tenant->id, 'Zz single');

    Livewire::test('notifications::notification-bell')->assertDontSeeHtml('data-notification-tenant');

    $this->user->tenants()->attach(Tenant::factory()->create()->id);

    Livewire::test('notifications::notification-bell')->assertSeeHtml('data-notification-tenant');
});

it('does not open a notification of a tenant the person does not work in', function (): void {
    $foreign = $this->service->send($this->user->id, Tenant::factory()->create()->id, 'Zz left tenant');

    Livewire::test('notifications::notification-bell')
        ->call('openNotification', $foreign->id)
        ->assertStatus(404);

    expect(TenantHelper::getSelectedTenantId())->toBe($this->tenant->id);
});
