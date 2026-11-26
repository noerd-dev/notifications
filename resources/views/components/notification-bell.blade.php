<?php

use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Noerd\Facades\Noerd;
use Noerd\Helpers\FormatHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\Tenant;
use NoerdNotifications\Services\NotificationService;
use NoerdNotifications\Support\HeroiconName;

/**
 * The bell in the top bar: the signed-in person's notifications of EVERY tenant
 * they work in — a notification belongs to the person, its tenant only says
 * where its record lives (the same history the apps show). Unread badge, the
 * latest notifications, "mark all as read" and opening a notification's target.
 * A person with more than one tenant sees the tenant of every notification. The
 * tenant is NEVER switched automatically: a notification of another tenant opens
 * the notice `notifications::tenant-switch-notice`, whose button switches on the
 * person's click. Polls — no broadcasting needed.
 */
new class extends Component {
    #[Computed]
    public function userId(): ?int
    {
        $id = NoerdAuth::id();

        return $id === null ? null : (int) $id;
    }

    #[Computed]
    public function tenantId(): ?int
    {
        $tenantId = TenantHelper::getSelectedTenantId();

        return $tenantId === null ? null : (int) $tenantId;
    }

    /**
     * The tenants of the history: the person's memberships (an impersonation
     * shrinks them to its tenant) plus the selected one (a super admin may work
     * in a tenant without a membership), id => name.
     *
     * @return Collection<int, string>
     */
    #[Computed]
    public function tenantNames(): Collection
    {
        $user = NoerdAuth::user();

        if ($user === null || $this->tenantId === null) {
            return collect();
        }

        $ids = $user->tenants()->pluck('tenants.id')->map(fn(mixed $id): int => (int) $id)->push($this->tenantId)->unique()->values();

        return Tenant::query()->whereKey($ids->all())->pluck('name', 'id')->mapWithKeys(fn(mixed $name, mixed $id): array => [(int) $id => (string) $name]);
    }

    /**
     * @return list<int>
     */
    #[Computed]
    public function tenantIds(): array
    {
        return $this->tenantNames->keys()->all();
    }

    public function markAllAsRead(NotificationService $notifications): void
    {
        if ($this->userId && $this->tenantIds !== []) {
            $notifications->markAllAsReadAcrossTenants($this->userId, $this->tenantIds);
        }
    }

    public function openNotification(int $notificationId, NotificationService $notifications)
    {
        abort_unless($this->userId && $this->tenantIds !== [], 404);

        // Another person's notification, or one of a tenant they left, does not exist here.
        $notification = $notifications->historyQuery($this->userId, $this->tenantIds)->find($notificationId);

        abort_unless($notification, 404);

        $notifications->markIdsAsRead($this->userId, $this->tenantIds, [(int) $notification->id]);

        $target = $notification->notificationTarget();

        if ((int) $notification->tenant_id !== $this->tenantId) {
            // The record lives in another tenant and cannot be opened here.
            // Switching is the person's decision: the notice offers it.
            Noerd::modal('notifications::tenant-switch-notice', ['notificationId' => (int) $notification->id]);

            return null;
        }

        if ($target->url !== null) {
            return $this->redirect($target->url);
        }

        if ($target->route !== null || $target->component !== null) {
            Noerd::modalFor($target->route, $target->component, $target->arguments);
        }

        return null;
    }

    public function with(NotificationService $notifications): array
    {
        if (! $this->userId || $this->tenantIds === []) {
            return ['unreadCount' => 0, 'notifications' => collect(), 'showTenant' => false];
        }

        return [
            'unreadCount' => $notifications->unreadCountAcrossTenants($this->userId, $this->tenantIds),
            'notifications' => $notifications->latestAcrossTenants($this->userId, $this->tenantIds),
            'showTenant' => count($this->tenantIds) > 1,
        ];
    }
}; ?>

@php
    $levelColors = [
        'success' => 'text-green-600',
        'warning' => 'text-amber-500',
        'error' => 'text-red-600',
        'info' => 'text-brand-primary',
    ];
@endphp

<div wire:poll.30s class="shrink-0">
    @if($this->tenantId)
        <x-noerd::action-menu align="right" width="w-80" wrapperClass="relative shrink-0" panelClass="max-h-[28rem] overflow-y-auto !py-0" :label="__('Notifications')">
            <x-slot:trigger>
                <button type="button" x-on:click="open = ! open" :aria-expanded="open" aria-haspopup="true"
                        aria-label="{{ __('Notifications') }}" title="{{ __('Notifications') }}"
                        class="relative flex cursor-pointer items-center justify-center rounded-full p-1 text-gray-500 hover:text-gray-800 focus:outline-hidden focus:ring-2 focus:ring-brand-border">
                    <x-icon name="bell" class="h-6 w-6" />
                    @if($unreadCount > 0)
                        <span data-unread-badge
                              class="absolute -right-1 -top-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-[10px] font-semibold leading-none text-white">
                            {{ $unreadCount > 9 ? '9+' : $unreadCount }}
                        </span>
                    @endif
                </button>
            </x-slot:trigger>

            <div class="sticky top-0 flex items-center justify-between gap-2 border-b border-gray-100 bg-white px-4 py-2">
                <span class="text-sm font-semibold text-gray-900">{{ __('Notifications') }}</span>
                @if($unreadCount > 0)
                    <button type="button" wire:click="markAllAsRead" x-on:click.stop
                            class="cursor-pointer text-xs text-brand-primary hover:underline">
                        {{ __('Mark all as read') }}
                    </button>
                @endif
            </div>

            @forelse($notifications as $notification)
                <button type="button" role="menuitem" wire:key="notification-{{ $notification->id }}"
                        wire:click="openNotification({{ $notification->id }})" x-on:click="open = false"
                        @class([
                            'flex w-full cursor-pointer gap-3 border-b border-gray-50 px-4 py-3 text-left hover:bg-gray-50',
                            'bg-brand-primary/5' => $notification->isUnread(),
                        ])>
                    <x-icon :name="HeroiconName::orFallback($notification->icon)" @class(['mt-0.5 h-5 w-5 shrink-0', $levelColors[$notification->level] ?? $levelColors['info']]) />
                    <span class="min-w-0 flex-1">
                        @if($showTenant && $this->tenantNames->has((int) $notification->tenant_id))
                            <span data-notification-tenant @class([
                                'mb-0.5 flex items-center gap-1 truncate text-xs font-medium',
                                'text-gray-500' => (int) $notification->tenant_id === $this->tenantId,
                                'text-amber-600' => (int) $notification->tenant_id !== $this->tenantId,
                            ])>
                                <x-icon name="building-office" class="h-3.5 w-3.5 shrink-0" />
                                <span class="truncate">{{ $this->tenantNames->get((int) $notification->tenant_id) }}</span>
                            </span>
                        @endif
                        <span @class(['block truncate text-sm text-gray-900', 'font-semibold' => $notification->isUnread()])>{{ $notification->title }}</span>
                        @if($notification->body)
                            <span class="block text-xs text-gray-600 line-clamp-2">{{ $notification->body }}</span>
                        @endif
                        <span class="mt-0.5 block truncate text-xs text-gray-400">
                            {{ $notification->created_at->locale(FormatHelper::locale())->diffForHumans() }}
                        </span>
                    </span>
                    @if($notification->isUnread())
                        <span class="mt-2 h-2 w-2 shrink-0 rounded-full bg-red-600"></span>
                    @endif
                </button>
            @empty
                <div class="px-4 py-6 text-center text-sm text-gray-500">{{ __('No notifications') }}</div>
            @endforelse
        </x-noerd::action-menu>
    @endif
</div>
