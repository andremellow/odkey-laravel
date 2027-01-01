@verbatim
# odkey (odkey/laravel)

Sensitive actions of this app wait for an approval on the signed-in person's phone. Read "Who does what" and "What you build" in `vendor/odkey/laravel/README.md` before writing code: it has examples to copy.

- This app manages everything: who approves, their phones and what is protected. Never send anyone to odkey's site or to the ODKey Control Center to register or to scan. The QR exists only on the page of this app that has `<x-odkey::devices />`, for the person signed in there, who needs no ODKey account.
- The Control Center is only where the company's owner creates the app, copies the install command and sees the seats.
- After `php artisan odkey:install <code>` build three parts: (1) a screen for administrators with `Odkey::registerPerson($user)`, `Odkey::cancelPerson($user)` and `Odkey::replacePhone($user, by: $admin)`; (2) a page behind the sign-in with `<x-odkey::devices />` (inside `wire:ignore` in Livewire); (3) the protected actions, with `Odkey::authorize()` or the middleware `odkey.approve:action,once,300`.
- `authorize`, `replacePhone` and `stopRequiring` throw `ApprovalRequired` while the phone hasn't answered. That is not a failure: show "Approve on your phone" and call the same thing again with the same data. The middleware answers `428` for the same reason.
- Someone with more than one phone is asked on all of them, and the first answer settles it. `device` of an approval is null until one answers: don't show a phone's name while it waits.
- Requests go only encrypted. A `RelayError` that says to update the odkey app is for the person to read: they update the app on the phone and open it once. Nothing in this app changes that.
- An administrator registers people. Don't register someone because they opened their own page: whoever stole the password could link their own phone. The first administrator is registered on the server, with `php artisan odkey:person register <user id>`.
- Call `cancelPerson` before deleting a user, or the seat stays taken. Never "fix" a blocked person with `stopRequiring`: it lifts the protection.
- An app installed without a code has no seats: skip part 1, because `registerPerson` and the others throw there.
@endverbatim
