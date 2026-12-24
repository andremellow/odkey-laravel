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

### Setting the values by hand

When `.env` can't be written (a hosted environment, a secrets manager), generate the values yourself and
put them in the environment. None of them is issued by odkey: the relay learns the id, the name and the
**public** key when `php artisan odkey:register` runs, signed with the private key.

| Variable | What it is | Format |
| --- | --- | --- |
| `ODKEY_SERVICE_ID` | The app's id on the relay | `svc-` and then 3 to 60 letters, digits, `.`, `_` or `-`, starting with a letter or digit (64 at most in all). Random (`svc-3f9a1c2b7d4e6f80`) or readable (`svc-myapp`). Bound to the key on first registration |
| `ODKEY_SERVICE_NAME` | Shown on the iPhone | Free text, 120 characters at most |
| `ODKEY_SERVICE_KEY` | The app's private key, the real secret | A **P-256** (prime256v1) private key in PEM, then base64 on **one line**. Other curves (secp256k1, P-384, …) are refused |
| `ODKEY_SUBJECT_SECRET` | Turns each user id into the opaque name the relay sees | Any random string; 32 bytes or more. Optional (falls back to `APP_KEY`), but set it: if it changes, every linked iPhone must be linked again |

Generate them in your own terminal and copy them straight to the environment and to your password
manager. Never paste the key in a chat, a ticket or the repository.

```bash
# ODKEY_SERVICE_ID
echo "svc-$(openssl rand -hex 8)"

# ODKEY_SERVICE_KEY (P-256, PEM, base64 on one line)
openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 | base64 | tr -d '\n'

# ODKEY_SUBJECT_SECRET
openssl rand -hex 32
```

An existing P-256 PEM file becomes the value with `base64 < key.pem | tr -d '\n'`.

Then, once the app runs with these values: `php artisan odkey:register`.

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
