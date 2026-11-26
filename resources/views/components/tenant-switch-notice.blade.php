<?php

use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\Tenant;
use NoerdNotifications\Models\Notification;
use NoerdNotifications\Services\NotificationService;

/**
 * Shown by the bell for a notification of ANOTHER tenant than the selected
 * one: its record lives there, so it cannot be opened here. The tenant is
 * NEVER switched automatically — only the button of this notice switches,
 * and only on the person's click.
 *
 * The notification id is a modal argument (client input): it is resolved
 * again on every request through the person's own history.
 */
new class extends Component {
    #[Locked]
    public int $notificationId;

    public function mount(): void
    {
        abort_unless($this->notification() !== null, 404);
    }

    #[Computed]
    public function tenantName(): string
    {
        return (string) Tenant::query()->whereKey($this->notification()?->tenant_id)->value('name');
    }

    public function switchTenant(): void
    {
        $notification = $this->notification();

        abort_unless($notification !== null, 404);

        $tenantId = (int) $notification->tenant_id;

        abort_unless(NoerdAuth::user()->canAccessTenant($tenantId), 403);

        TenantHelper::setSelectedTenantId($tenantId);

        // A full page load: the record opens in the tenant just selected.
        $this->redirect($notification->notificationTarget()->relativeUrl() ?? route('noerd.apps', absolute: false));
    }

    /**
     * The notification of the signed-in person in a tenant they may enter, or null.
     */
    private function notification(): ?Notification
    {
        $user = NoerdAuth::user();

        if ($user === null) {
            return null;
        }

        $tenantIds = $user->accessibleTenants()->pluck('id')->map(fn(mixed $id): int => (int) $id)->all();

        return app(NotificationService::class)->historyQuery((int) $user->id, $tenantIds)->find($this->notificationId);
    }
}; ?>

<x-noerd::page>
    <x-slot:header>
        <x-noerd::modal-title>{{ __('Switch tenant first') }}</x-noerd::modal-title>
    </x-slot:header>

    <x-noerd::tab-content :layout="[]" :modelId="$notificationId" :showBlock="false">
        <x-slot:tab1>
            <p class="text-sm text-gray-700" data-tenant-switch-notice>
                {{ __('This notification belongs to :tenant. Switch to this tenant to open it.', ['tenant' => $this->tenantName]) }}
            </p>
        </x-slot:tab1>
    </x-noerd::tab-content>

    <x-slot:footer>
        <div class="ml-auto flex items-center gap-2">
            <x-noerd::button variant="secondary" wire:click="$dispatch('closeTopModal')">{{ __('Cancel') }}</x-noerd::button>
            <x-noerd::button variant="primary" wire:click="switchTenant">{{ __('Switch to :tenant', ['tenant' => $this->tenantName]) }}</x-noerd::button>
        </div>
    </x-slot:footer>
</x-noerd::page>
