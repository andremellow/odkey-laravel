# odkey for Laravel

Ask the signed-in person's iPhone to approve sensitive actions: publish a template, delete a project,
change who can sign in. A leaked password is not enough; the iPhone in their hand is.

The app has **one** odkey identity (a P-256 key in `.env`), the same for every user. Each person links
their iPhone once; the app stores that iPhone's **public** key and checks every approval with it. The
relay in the middle only routes messages: it can't approve anything.

## Install

> **Installing with a code is not open yet.** The ODKey Control Center doesn't give codes for now, so use
> [Without the ODKey Control Center](#without-the-odkey-control-center). What this page says about codes and
> about managing people is for when it opens.

With a service created in the ODKey Control Center, which counts seats and lets you manage people from your own
system:

```bash
composer require odkey/laravel
php artisan migrate
php artisan odkey:install <code>
```

The code works once and for an hour. The key is made
on your server and kept in the database, encrypted with `APP_KEY`: nobody sees it, and there is nothing
to copy to the environment. Then see [Manage people](#manage-people).

- Run the command once per environment, on one server. Restart queue workers and Octane afterwards.
- The app's scheduler must be running (`php artisan schedule:run` every minute). It runs `odkey:sync`,
  which delivers what the Control Center or the relay didn't get the first time.
- To rotate `APP_KEY`, put the old one in `APP_PREVIOUS_KEYS`. Without it the identity can't be read, and
  protected actions stop.
- The name people see on the phone comes from the Control Center. `php artisan odkey:register` on deploy fetches it.

### Without the ODKey Control Center

The way that works today, and the one of every app installed so far:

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
Linking another iPhone, or removing one, is itself approved by an iPhone already linked. Removing one here
ends every approval it gave, at once. If the person removes your app inside odkey on the iPhone instead, your app only
finds out the next time it asks that iPhone, so a `window` approval can last until its time ends.

## Manage people

For an app installed with a code. Your administrators do this from your own system, for example with a
button on the user's page. Checking who is an administrator is up to your app.

```php
use Odkey\Laravel\Exceptions\NoSeatAvailable;
use Odkey\Laravel\Facades\Odkey;

try {
    $person = Odkey::registerPerson($user);   // takes a seat; now this person can scan the QR
} catch (NoSeatAvailable $e) {
    // $e->used of $e->limit seats are taken. Nothing changed for this person.
}

Odkey::cancelPerson($user);                   // blocked at once, phones forgotten, seat given back
Odkey::replacePhone($user, by: $admin);       // lost phone: cut it, keep the seat, scan a new QR
Odkey::stopRequiring($user, by: $admin);      // this person no longer needs a phone; seat given back

Odkey::person($user)?->state;                 // new, registered, cancelled or released
Odkey::service()['seats'];                    // ['limit' => 10, 'used' => 4]
```

- **Registering** with the Control Center down returns the person with `pending` true and finishes by itself. With
  no seat free it throws, and isn't tried again until someone calls it again. Someone who links no phone
  in 7 days loses the seat; register them again.
- **Cancelling** never waits for the Control Center. Protected actions of a cancelled person are refused with
  `AccessBlocked`, also while the Control Center or the relay is down. It does **not** lift the protection.
- **`stopRequiring`** does, and it is the only thing that does: nothing the Control Center or the relay answers
  lets anyone act without a phone. `authorize` then returns at once, with an approval whose status is
  `not_required`.
- **`stopRequiring` and `replacePhone`** need `$by` to approve on their own phone. They throw
  `ApprovalRequired` like `authorize` does: wait, then call them again.
- **Before deleting a user**, call `cancelPerson`. Otherwise the seat stays taken.

`GET /odkey/person` says whether the signed-in person can link: `{"ready": true}`, or `ready` false and a
`reason`. The devices screen uses it to wait for the registration.

`AccessBlocked` answers `403 {"error": "odkey_access_blocked", "reason": …}`, and asking again doesn't
help: `cancelled`, `not_registered`, `pending`, `service_suspended` or `person_not_allowed`.
`NoSeatAvailable` answers `409 {"error": "odkey_no_seat"}` with the seats.

From the server, for the first administrator or when no administrator has a phone left:

```bash
php artisan odkey:person register 1
php artisan odkey:person new-phone 1
php artisan odkey:person cancel 1
```

### Move an app that already uses odkey

Nobody has to scan again. On the Control Center, make a code for the id the app already has, and keep
`ODKEY_SERVICE_ID`, `ODKEY_SERVICE_KEY` and `ODKEY_SUBJECT_SECRET` as they are. If `ODKEY_SUBJECT_SECRET`
isn't set, leave it unset.

```bash
php artisan odkey:install <code>
php artisan odkey:register-linked
```

The second command registers everyone who already has a phone, so have enough seats first. It can be run
again, and approvals work in between.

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

- `odkey_identities`: this app's key and subject secret, encrypted, when it was installed with a code.
- `odkey_people`: who was registered, cancelled or released, and the last order sent to the Control Center.
- `odkey_devices`: each person's linked iPhones (public key, name, check code).
- `odkey_approvals`: each approval asked, its state (`pending`, `approved`, `denied`, `expired`,
  `consumed`) and until when it can be used.

The relay sees the app's id, an opaque id per person (an HMAC of the user id), the policy and the time
asked. The action, its data's hash and the summary can also travel encrypted for the person's iPhone, so the
relay can't read them. That needs an odkey app and a relay that support it, and **the relay in service doesn't
yet**: for now it sees those three while a request is in transit. The account label is never sent in the clear.
It starts by itself when both support it. `ODKEY_REQUIRE_ENCRYPTION=true` refuses to ask when it can't
encrypt, which today means every request.

## Updating from 0.1

Run `php artisan migrate` **in the same deploy** as the update. Until it runs, asking for an approval fails:
nothing passes, but nobody can approve either. Nobody has to link their iPhone again, and nothing changes in how
the app is installed. An app on `^0.1` doesn't get this version by itself: ask for `^0.2`.
