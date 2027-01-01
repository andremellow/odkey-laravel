# odkey for Laravel

Ask the signed-in person's phone to approve sensitive actions: publish a template, delete a project,
change who can sign in. A leaked password is not enough; the phone in their hand is.

The app has **one** odkey identity (a P-256 key in `.env`), the same for every user. Each person links
their phone once; the app stores that phone's **public** key and checks every approval with it. Someone with
more than one phone is asked on all of them and answers on any. The relay in the middle only routes messages:
it can't approve anything.

## Who does what

**Your app manages everything: who approves, their phones and what is protected.** People do it all on pages of
your app, signed in as they already are. odkey has no page where they register or scan.

| Who | Where | What |
|---|---|---|
| The company's owner | [ODKey Control Center](https://app.odkey.dev) | Creates the app once, copies the install command, sees how many seats are used |
| A developer | Your app's code | Runs the install command and builds [the three parts below](#what-you-build) |
| An administrator of your app | A page of **your app** | Chooses who approves, cancels them, and replaces a lost phone |
| Each person who approves | A page of **your app**, signed in | Scans the QR on it with the odkey app on their phone, once |
| The same person, later | Their phone | Approves or denies each request |

In this order: create the app in the Control Center, install, build the three parts, register a person, and that person
scans. Before the parts exist there is nothing to scan.

- **Nobody scans on odkey's site or in the Control Center.** The QR exists only on the page of your app that has
  `<x-odkey::devices />`, and is made for the person signed in there.
- **People who approve have no ODKey account**, password or invitation. They need the odkey app from the App Store.
- The Control Center doesn't list people by name and can't add them. It only knows an opaque id.

> **If you are a coding agent:** don't send the person you work for to odkey's site to scan. Build the three parts,
> then tell them which page of their own app to open.

## Install

With an app created in the ODKey Control Center, which counts seats and lets you manage people from your own
system. It gives you these commands with the code in them:

```bash
composer require odkey/laravel
php artisan migrate
php artisan odkey:install <code>
```

The code works once and for an hour. The key is made
on your server and kept in the database, encrypted with `APP_KEY`: nobody sees it, and there is nothing
to copy to the environment. Then [build the three parts](#what-you-build).

> **The odkey app matters.** The App Store still has version 0.5, which links to your app only if that iPhone is
> also paired with a Mac. From 0.6 on it needs no Mac; that version is still being tested and isn't on the App
> Store.
>
> Approvals need it too: requests go only encrypted, and 0.5 can't open them. Someone with 0.5 updates the app and
> opens it once; nobody links again.
>
> odkey for Android works too, but isn't out yet.

- Run the command once per environment, on one server. Restart queue workers and Octane afterwards.
- The app's scheduler must be running (`php artisan schedule:run` every minute). It runs `odkey:sync`,
  which delivers what the Control Center or the relay didn't get the first time.
- To rotate `APP_KEY`, put the old one in `APP_PREVIOUS_KEYS`. Without it the identity can't be read, and
  protected actions stop.
- The name people see on the phone comes from the Control Center. `php artisan odkey:register` on deploy fetches it.

### Without the ODKey Control Center

For an app that isn't in the Control Center. There are no seats and nobody to register: whoever can open the page
with the QR can link their phone, so skip the first of the three parts.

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
| `ODKEY_SERVICE_NAME` | Shown on the phone | Free text, 120 characters at most |
| `ODKEY_SERVICE_KEY` | The app's private key, the real secret | A **P-256** (prime256v1) private key in PEM, then base64 on **one line**. Other curves (secp256k1, P-384, …) are refused |
| `ODKEY_SUBJECT_SECRET` | Turns each user id into the opaque name the relay sees | Any random string; 32 bytes or more. Optional (falls back to `APP_KEY`), but set it: if it changes, every linked phone must be linked again |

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

## What you build

First add the trait to the model that signs in:

```php
use Odkey\Laravel\Concerns\HasOdkeyDevices;

class User extends Authenticatable
{
    use HasOdkeyDevices;
}
```

### 1. A screen where your administrators choose who approves

Usually buttons on the page of a user. odkey doesn't know who is an administrator: protect these routes yourself.

```php
// app/Http/Controllers/OdkeyPeopleController.php
namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Odkey\Laravel\Exceptions\ApprovalDenied;
use Odkey\Laravel\Exceptions\NoDeviceLinked;
use Odkey\Laravel\Facades\Odkey;

class OdkeyPeopleController
{
    /** Takes a seat. From now on this person can scan the QR on their own page. */
    public function store(User $user)
    {
        $person = Odkey::registerPerson($user); // no seat free: answers 409 by itself

        return response()->json(['state' => $person->state, 'pending' => $person->pending]);
    }

    /** Blocks them at once, forgets their phones and gives the seat back. Also call it before deleting a user. */
    public function destroy(User $user)
    {
        Odkey::cancelPerson($user);

        return response()->json(['state' => 'cancelled']);
    }

    /** Lost phone. The administrator approves on their own: answers 428 until then. */
    public function replacePhone(Request $request, User $user)
    {
        try {
            Odkey::replacePhone($user, by: $request->user());
        } catch (ApprovalDenied|NoDeviceLinked $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['message' => 'The old phone is cut. Now the person scans the QR again.']);
    }
}
```

```php
// routes/web.php
use App\Http\Controllers\OdkeyPeopleController;

Route::middleware(['auth', 'can:manage-users'])->group(function () { // your own rule for administrators
    Route::post('/users/{user}/odkey', [OdkeyPeopleController::class, 'store']);
    Route::delete('/users/{user}/odkey', [OdkeyPeopleController::class, 'destroy']);
    Route::post('/users/{user}/odkey/new-phone', [OdkeyPeopleController::class, 'replacePhone']);
});
```

- To show where each person is: `Odkey::person($user)?->state` (`new`, `registered`, `cancelled`, `released`, or null
  for someone never registered) and `Odkey::hasDevice($user)`.
- The first administrator has nobody to register them: `php artisan odkey:person register <user id>`, on the server.
- **Don't register someone just because they opened their own page.** Whoever stole a password could then link their
  own phone. Let an administrator do it, or a rule that already ran before.

### 2. A page where each person links their phone

Where they manage their account, behind your sign-in:

```blade
<x-odkey::devices />
```

That is the whole page: it makes the QR, waits for the scan, lists the phones and removes them. In a Livewire
component put it inside `<div wire:ignore>`. Without Blade, build it on [the routes it uses](#link-a-phone).

### 3. The actions that need an approval

On a route, with nothing to change in the controller:

```php
Route::delete('/projects/{project}', DestroyProject::class)
    ->middleware(['auth', 'odkey.approve:projects.delete,once,300']);
```

It answers `428` until the phone approves, so the page has to wait and send the same request again. This does it, also
for replacing a phone:

```js
async function withApproval(url, options, onWaiting) {
    for (;;) {
        const response = await fetch(url, options);
        if (response.status !== 428) return response;

        let { approval } = await response.json();
        onWaiting(approval); // show "Approve on your phone"
        while (approval.status === 'pending') {
            await new Promise((resolve) => setTimeout(resolve, 2000));
            approval = await (await fetch('/odkey/approvals/' + approval.id, { headers: { Accept: 'application/json' } })).json();
        }
        if (approval.status !== 'approved') throw new Error('Not approved on the phone.');
    }
}
```

In Livewire, call the same method again while it waits:

```php
// app/Livewire/DeleteProject.php
namespace App\Livewire;

use App\Models\Project;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Odkey\Laravel\Exceptions\AccessBlocked;
use Odkey\Laravel\Exceptions\ApprovalDenied;
use Odkey\Laravel\Exceptions\ApprovalRequired;
use Odkey\Laravel\Exceptions\NoDeviceLinked;
use Odkey\Laravel\Facades\Odkey;

class DeleteProject extends Component
{
    #[Locked]
    public Project $project;

    #[Locked]
    public bool $waiting = false;

    public function delete(): void
    {
        // Check here that this person may delete it: an approval doesn't replace your own rules.
        $this->waiting = false;
        try {
            Odkey::authorize(auth()->user(), 'projects.delete', ['project' => $this->project->id], "Delete {$this->project->name}");
        } catch (ApprovalRequired) {
            $this->waiting = true;

            return;
        } catch (ApprovalDenied|NoDeviceLinked|AccessBlocked $e) {
            $this->addError('odkey', $e->getMessage());

            return;
        }

        $this->project->delete();
        $this->redirect('/projects');
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                <button wire:click="delete">Delete</button>
                @if ($waiting) <p wire:poll.2s="delete">Approve on your phone…</p> @endif
                @error('odkey') <p role="alert">{{ $message }}</p> @enderror
            </div>
            BLADE;
    }
}
```

The rest of this page is the reference.

## Link a phone

`<x-odkey::devices />` goes on a page of your app, for the person signed in (it needs the `web` and `auth`
middleware, like the rest of that page).

It shows a QR the odkey app scans (Settings › Link an app), waits for the link and shows the check code
both screens must match. The first phone is linked on trust, so show this right after a fresh sign-in.
Linking another phone, or removing one, is itself approved by a phone already linked. Removing one here
ends every approval it gave, at once. What was waiting goes on with the other phones. If the person removes your
app inside odkey on the phone instead, your app only finds out the next time it asks that phone, so a `window` approval can last until its time ends.

The routes under it, for a page of your own. All are for the signed-in person, and answer JSON:

| Route | What it does |
|---|---|
| `GET /odkey/person` | Can this person link now? `{"ready": true}`, or `ready` false and why |
| `POST /odkey/links` | Makes a QR: `svg`, `code` and `expires_at` |
| `GET /odkey/links/{code}` | `{"linked": true, "device": …}` once it was scanned. Ask every 2 seconds |
| `GET /odkey/devices` | Their phones |
| `DELETE /odkey/devices/{id}` | Removes one, approved on a phone |
| `GET /odkey/approvals/{id}` | How an approval is going |

Their guard is the one of `web`. For another one, publish the config (`--tag=odkey-config`) and change
`routes.middleware`.

### More than one phone

Every linked phone is asked, each with a request of its own, and the first answer settles it. The request then
leaves the other phones.

- If a check finds one phone that approved and another that denied, the denial counts. If it finds two approvals, the
  one with less time counts. A `once` approval runs the action once, whoever approved.
- **A lost phone is asked too**, until it is removed. Its notification doesn't say what is asked and odkey opens with
  biometrics, but whoever can open it can keep denying. Remove it from another phone, or have an administrator
  call `replacePhone`, which cuts **all** of the person's phones: they link each one again.
- A phone whose odkey can't open encrypted requests isn't asked. If no phone can, asking throws a `RelayError` that
  says to update the app.
- Each phone asked counts in the relay's limits for your app.

### A lost phone, in an app without the Control Center

`replacePhone` and `odkey:person new-phone` are only for an app connected to the Control Center. If someone there
loses their only phone, connect the app first, [with the id it already has](#move-an-app-that-already-uses-odkey).
Then register the person and replace the phone.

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
Odkey::replacePhone($user, by: $admin);       // lost phone: cut all their phones, keep the seat, scan a new QR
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
    // Waiting on the phone: show "Approve on your phone", watch $e->approval, then call again.
}

$project->delete();
```

`authorize` returns once the phone approved **this action with this data**; a `once` approval is spent
right there, so doing it again asks again. `ApprovalDenied` and `NoDeviceLinked` say why it can't run.

Policies:

| Policy | Means |
|---|---|
| `once` (default) | One use of this action with this data, within the time granted |
| `window` | The action, with any data, as often as needed until the time granted ends |

```php
Odkey::authorize($user, 'billing.admin', [], 'Open billing settings', policy: 'window', ttl: 900);
```

The person sees the app's name, the account, the summary and the action on the phone, and can shorten
the time (never lengthen it).

On a route:

```php
Route::delete('/projects/{project}', DestroyProject::class)
    ->middleware('odkey.approve:projects.delete,once,300');
```

Until approved it answers `428` with `{"error": "odkey_approval_required", "approval": {"id": …}}`.
Watch `GET /odkey/approvals/{id}` until `status` is `approved`, then send the request again.

`device` there is the name of the phone. When several phones were asked it is null until one answers, and stays null
if none does. In PHP, `$approval->device` is the first phone asked until one answers, so show `device` of
`$approval->toPublicArray()` instead.

`Odkey::granted($user, $action, $data)` only checks (and spends a `once` approval); it never asks.

## Name your actions

Prefix them with your package or area (`feedback.template.publish`), so the person knows where a
request comes from. `odkey.device.*` is used by this package.

## What is stored

- `odkey_identities`: this app's key and subject secret, encrypted, when it was installed with a code.
- `odkey_people`: who was registered, cancelled or released, and the last order sent to the Control Center.
- `odkey_devices`: each person's linked phones (name, check code and public keys: the one that approves, the one
  requests are encrypted for, and the one that can only prove a denial).
- `odkey_approvals`: each approval asked, its state (`pending`, `approved`, `denied`, `expired`,
  `consumed`) and until when it can be used.
- `odkey_approval_requests`: when more than one phone was asked, the request each one got and its answer.

The relay sees the app's id, an opaque id per person (an HMAC of the user id), the policy and the time
asked. The action, its data's hash, the summary and the account label always travel encrypted for the person's
phone, so the relay can't read them. That needs odkey 0.6 or newer on an iPhone, or odkey for Android.

## Updating from 0.1

Run `php artisan migrate` **in the same deploy** as the update. Until it runs, asking for an approval fails:
nothing passes, but nobody can approve either. Nobody has to link their phone again, and nothing changes in how
the app is installed. An app on `^0.1` doesn't get this version by itself: ask for `^0.2`.

What changed after 0.2.1 is in the [changelog](CHANGELOG.md).

## License

MIT. See [LICENSE](LICENSE).
