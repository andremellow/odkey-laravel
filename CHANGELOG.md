# Changelog

What changes for an app that uses `odkey/laravel`. It starts after 0.2.1.

## 0.3.0

**Run `php artisan migrate` in the same deploy.** It adds two columns to `odkey_devices` and the table
`odkey_approval_requests`, and changes nothing that is there. Until it runs, asking, checking and removing a phone can
fail with a database error; nothing passes. Running it before the new code is safe. Nobody links their phone again.

### Changed: every linked phone is asked

Someone with more than one phone used to be asked only on the one linked last. Now each phone gets a request of its
own, any of them can answer, and the request then leaves the others. If a check finds an approval and a denial, the
denial counts.

- `authorize` and the middleware are used as before, and there is still one approval to follow.
- In `GET /odkey/approvals/{id}`, `device` is null while several phones are asked, and when none of them answered.
  With one phone it is the phone's name, as before.
- Linking or removing a phone can be approved on any linked phone.
- A lost phone is asked too, until it is removed.
- Each phone asked counts in the relay's limits for your app.

### Changed: requests go only encrypted

- **A phone with odkey 0.5 isn't asked** until the person updates the app and opens it once. Someone with no other
  phone can't approve until then: `RelayError` says so.
- `require_encryption` (`ODKEY_REQUIRE_ENCRYPTION`) is gone, as if it were always on. An app that still sets it sees no
  difference.
- A request that was waiting in the clear during the update becomes `expired` when it is answered. Ask again.
  One that was waiting encrypted still counts, and so does an approval already given.

### Added

- A denial counts when the phone signs it with the key it makes its calls with, which needs no biometrics. Approvals
  still count only with the key that needs them. No odkey app denies that way yet.
- A phone that had to make a new key for encrypted requests goes on working, with nothing to link again.

### Fixed: dates

- Linking a phone failed with a `TypeError` in an app with immutable dates (`Date::use(CarbonImmutable::class)`).
  `LinkSession::$expiresAt` is now a `Carbon\CarbonInterface`.
- An approval's `expires_at` was stored in UTC also when the app's timezone is another. East of UTC the approval expired
  at the first check; west of it, it seemed to wait for hours.
- In an app with the Control Center, the day a registered person has to link a phone by (`link_by` in `odkey_people`)
  was stored in UTC too, some hours off in another timezone.
- A time that the relay gives is never later than the one asked for, and one that can't be read is a `RelayError`.

### Fixed: linking another phone from the page

- On the page with `<x-odkey::devices />`, linking another phone ended in "Something went wrong. Try again." when the
  person took about 18 seconds or more to approve it, and so did linking two in the same minute. Each route of the
  package now has a limit of its own, so the page's checks no longer use up the 10 QRs a minute a person can make.
  The limits are the same.

### Fixed, in an app with the Control Center

- A phone cut while the relay was down and then linked again lost its new link at the next `odkey:sync`.
- A phone cut between approving another one and its QR could still add it.

### Changed: the texts say "phone" instead of "iPhone"

Only words changed. Fields, columns, routes, config keys, events, action names and commands are the same
(`iphone_id` is still `iphone_id`), there is no migration, and nobody has to link again. An approval that was
waiting during the update still counts.

#### Translation keys

These texts of `<x-odkey::devices />` go through `__()`, so the text is also the key. An app that translated the
old keys shows English in those lines after updating, until it translates the new ones. An app that doesn't update
sees no change.

| Old key | New key |
| --- | --- |
| No iPhone linked yet. Sensitive actions will ask the iPhone you link here. | No phone linked yet. Sensitive actions will ask the phone you link here. |
| Open odkey on your iPhone, go to Settings › Link an app, and scan this code. | Open odkey on your phone, go to Settings › Link an app, and scan this code. |
| Link an iPhone | Link a phone |
| Approve on your linked iPhone to add another one… | Approve on your linked phone to add another one… |
| Approve on your iPhone to remove it… | Approve on your phone to remove it… |
| Denied on the iPhone. | Denied on the phone. |
| Linked. Check that the iPhone shows the same code: | Linked. Check that the phone shows the same code: |
| `iPhone`, the name shown for a phone that has none. It could not be translated | Phone |

`Phone` is a new key. If your app already translates it, for a phone number for example, that translation is what
shows for a phone with no name.

If you published the view to `resources/views/vendor/odkey`, your copy keeps the old texts.

#### Other texts

These are not translation keys. Check them if your app or its tests compare the message of an exception.

| Where | Old | New |
| --- | --- | --- |
| `ApprovalRequired` | Approve this on your iPhone. | Approve this on your phone. |
| `ApprovalDenied` | Denied on the iPhone. | Denied on the phone. |
| `NoDeviceLinked` | Link your iPhone on your account page in this app first. | Link your phone on your account page in this app first. |
| `RelayError` | The iPhone key did not match the link code. Nothing was linked. | The phone's key did not match the link code. Nothing was linked. |
| `RelayError` | The iPhone encryption key did not match the iPhone. Nothing was sent. | The phone's encryption key did not match the phone. Nothing was sent. |
| `RelayError` | This iPhone can't receive encrypted requests yet. Update the odkey app on it, open it once and try again. | This phone can't receive encrypted requests yet. Update the odkey app on it, open it once and try again. |
| `RelayError` | odkey: could not seal the request for this iPhone. | odkey: could not seal the request for this phone. |
| Request to link another one | Link another iPhone to this account | Link another phone to this account |
| Request to remove one with no name | Remove this iPhone from this account | Remove this phone from this account |
| `odkey:install`, help of `--name` | Name the iPhone shows (defaults to APP_NAME) | Name the phone shows (defaults to APP_NAME) |
| `odkey:install`, already installed | This app already has an odkey identity (…). Use --force to replace it: every linked iPhone would have to link again. | This app already has an odkey identity (…). Use --force to replace it: every linked phone would have to link again. |

## 0.2.2

### Changed: the license is MIT

The package is now under the MIT license (see `LICENSE`). Nothing else changed.
