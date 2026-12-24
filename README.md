# odkey for Laravel

Ask the signed-in person's iPhone to approve sensitive actions: publish a template, delete a project,
change who can sign in. A leaked password is not enough; the iPhone in their hand is.

The app has **one** odkey identity (a P-256 key in `.env`), the same for every user. Each person links
their iPhone once; the app stores that iPhone's **public** key and checks every approval with it. The
relay in the middle only routes messages: it can't approve anything.

## Install

```bash
composer require odkey/laravel
php artisan migrate
php artisan odkey:install
```

`odkey:install` writes `ODKEY_SERVICE_ID`, `ODKEY_SERVICE_NAME` and `ODKEY_SERVICE_KEY` to `.env` and
registers the app on the relay. In production put the same values in the environment (keep the key out
of the repository) and run `php artisan odkey:register` on deploy if you rename the app.

Packages installed in the app that use odkey (for example `andremellow/laravel-feedback`) share this one
identity: install once, in the app.

Add the trait to the model that signs in:

```php
use Odkey\Laravel\Concerns\HasOdkeyDevices;

class User extends Authenticatable
{
    use HasOdkeyDevices;
}
```

## Link an iPhone

Put the devices screen where the person manages their security (it needs the `web` and `auth`
middleware, like the rest of that page):

```blade
<x-odkey::devices />
```

It shows a QR the odkey app scans (Settings › Link an app), waits for the link and shows the check code
both screens must match. The first iPhone is linked on trust, so show this right after a fresh sign-in.
Linking another iPhone, or removing one, is itself approved by an iPhone already linked.

## Ask for approval

In code:

```php
use Odkey\Laravel\Facades\Odkey;
use Odkey\Laravel\Exceptions\ApprovalRequired;

try {
    Odkey::authorize($user, 'projects.delete', ['project' => $project->id], "Delete {$project->name}");
} catch (ApprovalRequired $e) {
    // Waiting on the iPhone: show "Approve on your iPhone", watch $e->approval, then call again.
}

$project->delete();
```

`authorize` returns once the iPhone approved **this action with this data**; a `once` approval is spent
right there, so doing it again asks again. `ApprovalDenied` and `NoDeviceLinked` say why it can't run.

Policies:

| Policy | Means |
|---|---|
| `once` (default) | One use of this action with this data, within the time granted |
| `window` | The action, with any data, as often as needed until the time granted ends |

```php
Odkey::authorize($user, 'billing.admin', [], 'Open billing settings', policy: 'window', ttl: 900);
```

The person sees the app's name, the account, the summary and the action on the iPhone, and can shorten
the time (never lengthen it).

On a route:

```php
Route::delete('/projects/{project}', DestroyProject::class)
    ->middleware('odkey.approve:projects.delete,once,300');
```

Until approved it answers `428` with `{"error": "odkey_approval_required", "approval": {"id": …}}`.
Watch `GET /odkey/approvals/{id}` until `status` is `approved`, then send the request again.

`Odkey::granted($user, $action, $data)` only checks (and spends a `once` approval); it never asks.

## Name your actions

Prefix them with your package or area (`feedback.template.publish`), so the person knows where a
request comes from. `odkey.device.*` is used by this package.

## What is stored

- `odkey_devices`: each person's linked iPhones (public key, name, check code).
- `odkey_approvals`: each approval asked, its state (`pending`, `approved`, `denied`, `expired`,
  `consumed`) and until when it can be used.

The relay sees the app's id, an opaque id per person (an HMAC of the user id), the action, the
summary and the account label while a request is in transit. See the protocol: `odkey/docs/protocol.md`,
section "Services".
