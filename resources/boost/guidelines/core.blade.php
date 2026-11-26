@verbatim
## Notifications Module

In-app notifications for noerd applications (Composer package `noerd/notifications`, namespace
`NoerdNotifications` — no `Noerd\` prefix; the monorepo mounts it at
`app-modules/noerd-notifications`). It is a SUPPORT module: no tenant app, no `app-configs/`, no
routes, no navigation, and it depends on `noerd/noerd` only. The framework rules come from the
`noerd/noerd` guideline — this block only adds what is specific to this module.

### Purpose
A bell in the top bar (right of the quick menu, left of the setup cog and the profile) with a red
badge for unread notifications, the latest 20 entries, "Mark all as read" and a click that marks an
entry read and opens its target. ANY module sends notifications through the API below — this
module never knows who sends them or what the targets are
- A notification belongs to the PERSON, its tenant only says where its record lives: the bell shows
  the signed-in person's notifications of EVERY tenant they work in (memberships — an impersonation
  shrinks them to its tenant — plus the selected tenant), with the tenant name when there are
  several (its own line above the title), the same history the mobile apps show
  (`noerd/push-notification`). The tenant is NEVER switched automatically: opening one of another
  tenant marks it read and opens the notice `notifications::tenant-switch-notice` ("switch tenant
  first"). Only its button switches (`canAccessTenant()` + `TenantHelper::setSelectedTenantId()`)
  and navigates to `NotificationTarget::relativeUrl()` (else the apps overview) — never a modal
  over a page of the old tenant. The notice resolves its `notificationId` again through the
  person's history (a modal argument is client input)

### Sending
- `app(NotificationService::class)->send(userId:, tenantId:, title:, body:, target:, level:, icon:, type:)`
  for a backend user, or `send(userId: null, …, notifiable: $model)` for ANY other recipient model
  (an employee account of an app) — exactly one of both. Recipient AND tenant are always explicit (senders are often queued jobs without a signed-in user);
  `level` is `info|success|warning|error`, `icon` a heroicon name (validated by
  `Support\HeroiconName` — an unknown name is stored as `null` and rendered as the bell, never
  thrown), `type` a free key of the sender (`liefertool.menu_imported`). Texts are stored already
  translated — translate with `__()` when sending. After every write `Events\NotificationSent`
  fires with the model — a host adds push/broadcast/mail there, never by extending the service
- Target: `NoerdNotifications\Support\NotificationTarget` — `route` + `component` + `arguments`
  for a RECORD (opened with `Noerd::modalFor()`: route first, component as fallback) or `url` for a
  plain page (navigated to). A notification without target is only marked read
- Laravel way: `NoerdUser` is `Notifiable`; a notification class whose `via()` returns
  `NoerdChannel::class` and whose `toNoerd($notifiable)` returns a `NoerdMessage` is stored the same
  way for any Eloquent notifiable (tenant from the message, else the notifiable's
  `selected_tenant_id`, else its `tenant_id`)
- The recipient is a MORPH without a foreign key (`notifiable_type`/`notifiable_id`, like Laravel's
  own notifications table). A deleted `NoerdUser` takes its notifications along (listener in the
  provider); the module owning another notifiable model calls `NotificationService::forget($model)`
  when it deletes one

### Structure
- `Models\Notification` (`noerd_notifications`, `BelongsToTenant`, `HasFactory`, `$guarded = []`):
  `tenant_id`, `notifiable_type`, `notifiable_id`, `type`, `title`, `body`, `icon`, `level`,
  `target` (json), `read_at`; `notifiable()` (morphTo), scopes `forNotifiable($model, $tenantId)`,
  `forUser($userId, $tenantId)` (the backend-user short form), `unread()`; `isFor($model)`,
  `markAsRead()`, `notificationTarget()`. `NotificationFactory` (states `recipient($modelOrUserId)`,
  `read()`, `level()`, `target()`) is what consumers' tests use
- `Services\NotificationService` (singleton): `send()`, `unreadCount()`, `latest()`,
  `markAllAsRead()` (each takes a backend user id OR a recipient model), `markAsRead()`,
  `recipientQuery()`, `forget($model)`, `prune($days)`; the HISTORY of a person across tenants —
  `historyQuery($recipient, $tenantIds)` is THE rule, used by the bell and the app API of
  `noerd/push-notification` — with `latestAcrossTenants()`, `unreadCountAcrossTenants()`,
  `unreadCountByTenant()`, `markAllAsReadAcrossTenants()`, `markIdsAsRead()` (query updates: a
  notification of another tenant than the request's is never saved as a model). Never build a
  second "which notifications are the person's" query
- `Support\NotificationTarget::relativeUrl()` — the page URL of a target (registered route with its
  arguments, else a safe relative `url`, `isSafeRelativePath()`); the bell and the apps open it
- Livewire `notifications::notification-bell` (`resources/views/components/`), registered on the
  core `ComponentSlotsRegistry` (slot `TOP_BAR`) in the provider through `callAfterResolving()` — no core change, no YAML.
  It polls (`wire:poll.30s`), uses `<x-noerd::action-menu>` with a custom trigger, and only ever
  loads notifications of the signed-in person in the tenants of their history
  (`openNotification()` answers 404 otherwise)
- Translations: `resources/lang/de.json` (English keys)

### Commands
- `php artisan noerd:install-notifications` — runs the migration (confirmation prompt); registers
  NO tenant app
- `php artisan noerd:update-notifications` — nothing to publish; exists for `noerd:update-all`
- `php artisan notifications:prune {--days=90}` — deletes notifications READ longer ago than the
  retention (`read_at`, never `created_at`); unread ones stay; the host schedules it

### Tests
- Pest tests in `tests/Feature`, bound to `NoerdNotifications\Tests\TestCase` (Orchestra
  Testbench + sqlite via `Noerd\Testing\ModuleTestCase`, `RefreshDatabase`). Standalone / CI:
  `composer install && vendor/bin/pest` in the package; from a host:
  `php artisan test --compact app-modules/noerd-notifications/tests` (the host's sequential
  `Testbench` suite — never in parallel with other suites)
- Targets are proven with a runtime route (`registerTestLivewireRoute()`) and `zz` components —
  never with a business module (`ModuleBoundaryTest`)
@endverbatim
