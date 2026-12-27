# A lock screen in front of your app

`Lock\LockScreen` is a `LockGate` for `TabbedViewer`: while the app is locked it shows a box with one field instead of
the tabs. This guide says what your app gives it, how to keep the secret that opens it, how the user changes that
secret, and what the lock does not do.

The package draws, asks and runs the stages. It holds no crypto and stores nothing: keeping the secret is your app's
job. The parts about that below are advice, not code in this package.

## Using it

```php
$status = new StatusMessage;
$runner = new TerminalRunner;
$screen = new LockScreen(new AppLock($store), $status, $runner->suspend(...));

(new TabbedViewer('demo', $makeTabs, $status, lockScreen: $screen, idleLockSeconds: 1800))->run($runner);
```

Give the viewer and the lock screen the same `StatusMessage`, so a failed unlock also shows in the status line.

## The contract

Your app implements `Lock\Lockable`:

| Method | Gives |
|---|---|
| `name()` | What is locked: "Project Demo" is shown as "Project Demo is locked". |
| `reason()` | The line under it: how to open it, or why something outside this screen locked it. "Locked by you." and the idle lock's text replace it until the next unlock. |
| `isProtected()` | Whether there is a secret at all. Without one the screen never locks. |
| `isLocked()`, `lock()` | The state, and locking now. `lock()` wipes whatever the unlock gave. The state may go from locked to open only inside `refresh()` or a plan (see below). |
| `partlyLocked()` | What was locked, when `lock()` leaves the app open. Empty otherwise. |
| `refresh()` | Called on every tick while the lock screen is up and no stage runs. True: draw again. |
| `policy()` | `PasswordOnly`, `PasswordOrKey` (the security key opens it alone) or `PasswordAndKey`. It sets the hint, and what Enter on an empty field and Ctrl+K do. |
| `asksForPin()` | Whether to ask for the security key's PIN on the lock screen before this attempt. |
| `labels()` | The names of the stages, shown in red before anything is typed. |
| `plan()` | The stages of one attempt, as an `UnlockPlan`. |

A lockable with a password only:

```php
public function plan(#[\SensitiveParameter] ?string $typed, bool $hardware, Closure $suspend, #[\SensitiveParameter] ?string $pin = null): UnlockPlan
{
    return new UnlockPlan(
        [
            new UnlockStep('Password', function () use ($typed): string {
                if (! $this->store->verify((string) $typed)) {
                    throw new UnlockFailed('Wrong password.');
                }

                return 'accepted';
            }),
            new UnlockStep('Items', fn (): string => $this->items->load().' items'),
        ],
        finish: function (): void {
            $this->locked = false;
        },
        abort: fn () => $this->items->forget(),
    );
}
```

### How the stages run
- One stage per tick. A stage first turns yellow and is drawn; on the next tick its work runs. It ends green with the
  short text it returns.
- A stage that throws ends red with the message (three rows at most; the field stays in sight), `abort()` is called, and the user can try again. The message of an
  `UnlockFailed` is shown as it is; any other exception is shown after "Could not unlock:". Never put what was typed in
  a message.
- A stage that worked but left something locked returns `new UnlockResult('...', StageLight::Red)`. The unlock goes on.
- After the last stage `finish()` is called, and the finished stages stay on screen for half a second. For one
  attempt either `finish()` or `abort()` ends it. If `finish()` itself throws, `abort()` is called after it.
- A stage blocks the screen while it works. Set `needsTouch` on the plan when the first stage waits for a security key:
  the screen then says "touch your security key now" before it waits.

### A lock that something else can open
Your app may keep the state elsewhere, such as in a service that another screen unlocks too. Read that state in
`refresh()` and keep the answer until the next one: `isLocked()` only goes from true to false inside `refresh()` or a
plan's stages and `finish`. The viewer builds its tabs right after those, so a change at any other moment leaves it without
tabs. Going from open to locked may happen at any moment.

### The security key's PIN
- `asksForPin()` returns true when this attempt uses a key that wants its PIN, and your key tool can be given the PIN.
  The screen asks for it and passes it to `plan()`.
- When your key tool asks for the PIN itself, return false and run that work through `$suspend($work, $notice)`: it gives
  the normal terminal back for that moment and prints the notice first.

### What the screen wipes, and what stays your job
- The screen wipes the typed password and the PIN when an attempt ends, when Esc clears the field and when it locks. It
  overwrites them with `sodium_memzero`.
- PHP overwrites a text only when nothing else holds it, and it makes copies while the user types. So this shortens how
  long a secret is in memory; it does not promise that no copy is left.
- Keep `$typed` and `$pin` inside the plan's closures only. A copy in a property of your lockable outlives the wipe.
- Wiping what the unlock gave (keys, decrypted data) is your job, in `lock()` and in the plan's `abort`.

## Keeping the secret

**With a keyring.** An app that already encrypts its data under a password uses that: the unlock succeeds when the
password opens the keyring. Store nothing extra, because a second record of the same password is one more thing to
attack and to keep in step.

**Without one.** Store a slow hash, never the password:

```php
$hash = sodium_crypto_pwhash_str($password, SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE);
$opens = sodium_crypto_pwhash_str_verify($hash, $typed);
```

- This is Argon2id with a salt of its own; the result holds the salt and the cost, so it is all you store.
- Put it in a file in the app's home folder: the folder 0700, the file 0600, created with that mode and not changed to it
  afterwards.
- Refuse an empty password before it reaches libsodium.
- Never put the password or the hash in a log, a config file in git, an answer or an error.

## Changing the secret

1. Ask for the old secret and check it, also when the app is open: an unlocked screen is no proof of who is there.
2. Ask for the new one twice.
3. Write the new hash to a new file in the same folder (mode 0600), flush it to the disk, then `rename()` it over the
   old one. A crash before the rename leaves the old secret valid; after it, the new one is.
4. Wipe both texts.

With a keyring, step 3 wraps the keyring's key again under the new password; the data itself is not encrypted again.

**A recovery key** is a second, long, random secret that opens the same lock, for when the password is forgotten. Show it
once, when the lock is made, and tell the user to keep it somewhere else. Store it like the password: as a hash of its
own, or as a second wrap of the keyring's key.

**When both are lost:**
- With a hash only, the user can delete the file and set a new secret, because the data was never encrypted.
- With a keyring, the data is gone. Say so when the lock is made.

## What the lock does not do

- It stops someone at the keyboard. It encrypts nothing by itself.
- Without encryption, anyone who can read the app's files can read the data without this screen.
- It does not protect against another program that runs as the same user.
- An unlocked app stays unlocked until Esc, Ctrl+L or the idle time (`idleLockSeconds`). Set an idle time.

## Later

One place for the lock of every tool (a shared settings package with a keyring) is an idea, not decided. Until then every
app keeps its own secret, as above.
