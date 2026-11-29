# Report: PHP quality checks (safety layer, PHP checks, first CI)

Build plan: `docs/build/part-1-weeks-1-4.md`, Week 1. Branch `php-quality-checks`, PR [#1](https://github.com/JonasJiunchetti/docrag-chat/pull/1).

## What was built

- **Approved change to `docs/foundations.md`.** CI moved from "none" to "GitHub Actions, required `php` job", logged in §13.
- **Pint:** a single-line argument rule, and the code reformatted to follow it.
- **Refactor:** a repository layer, plus `UserService` and `AuthService`, so the existing code follows the architecture rules. Behaviour is unchanged: all of the old tests pass with no edited assertions.
- **Pest arch tests** in `backend/tests/Arch/ArchitectureTest.php`.
- **Two custom PHPStan rules**, each with its own tests:
  - constructor-only injection;
  - no queries outside repositories.
- **Safety and agent config:**
  - `.claude/settings.json` deny rules;
  - two Claude Code hooks;
  - a 21-line `CLAUDE.md`.
- **CI and protection:**
  - `.github/workflows/ci.yml` with a `php` job;
  - branch protection on `main` requiring it.

Step 1 of the plan (create the monorepo) was skipped, because the repo already exists. The folders stay `backend/` and `frontend/` (the plan calls them `api/` and `web/`), and Sanctum is already installed.

## Each config in plain words

### Formatting and static analysis

**`backend/pint.json`**
- Pint is Laravel's code formatter. We keep the `laravel` preset, which foundations requires, and add `method_argument_space` with `on_multiline: ensure_single_line`.
- With that rule, Pint pulls a call's or signature's arguments back onto one line when they fit, so nobody wraps them by hand.

**`backend/phpstan.neon`**
- PHPStan (with Larastan for Laravel) reads the code without running it and finds type errors and wrong calls.
- It stays at **level 6**. The plan said 5, but foundations lock level 6, and the plan also says never to lower a threshold.
- It also registers our two custom rules.

### Code structure and arch tests

**`backend/app/Repositories/*`, `UserService`, `AuthService`, `IncomingDocument`**
- **Repositories** (Document, User, Session) are now the only classes that touch the database.
- **Transactions** live inside the repository methods (`DB::transaction`). A separate "transaction helper" would still call `DB::` somewhere, so it would add a class and gain nothing.
- **`UserService`** holds the user logic that used to sit in `UserController` and `PasswordController`: create, update, reset, change password, deactivate and reactivate.
- **`AuthService`** owns the login attempt.
- **`IncomingDocument` DTO.** `DocumentLibrary` used to take Laravel's `UploadedFile`, which is an `Illuminate\Http` class. It now takes this small plain object, built by the Form Request, so the service no longer depends on HTTP classes.

**`backend/tests/Arch/ArchitectureTest.php`.** Pest's `arch()` tests check which classes each namespace uses. There are five rules:

| Rule | What it enforces |
|------|------------------|
| controllers do not use the DB facade or query builders | `App\Http\Controllers` must not use `DB`, `Query\Builder` or `Eloquent\Builder` |
| services do not depend on `Illuminate\Http` | business logic stays free of HTTP classes |
| only repositories use the DB facade or query builders | the whole of `App` except `App\Repositories` |
| no debugging helpers are left in the code | `dd`, `dump`, `ray`, `var_dump` |
| `preset()->php()` | Pest's built-in "plain PHP hygiene" preset |

The plan's rule "controllers don't use Eloquent models" could not be written word for word:
- Pest arch only sees which class names a file uses. It cannot tell `Document::query()` (a query) from `Document $document` (route-model binding, an HTTP input).
- Forbidding models would break legitimate route binding.
- The custom PHPStan rule below catches the actual query calls instead.

Pest's `laravel` preset was left out because it conflicts with this codebase. `UserController` has extra actions (`resetPassword`, `deactivate`, `reactivate`), and `CreateAdmin` lacks the `Command` suffix. Adding exclusions to make the preset pass would have weakened it.

### Custom PHPStan rules

**`backend/phpstan/Rules/ConstructorInjectionOnlyRule.php`.** This is the "constructor-only injection" check. It is feasible as a small custom PHPStan rule.
- **What it checks:** in `App\Services`, `App\Repositories` and `App\Http\Controllers`, any method other than `__construct` (private ones included) must not have a parameter typed as a class from `App\Services` or `App\Repositories`.
- **What it allows:** FormRequests, route-bound models, DTOs and enums.
- **Limits:**
  - it matches by namespace, not by what is bound in the container;
  - it doesn't look at `App\Console` or `App\Jobs` `handle()` methods.

**`backend/phpstan/Rules/NoQueriesOutsideRepositoriesRule.php`.** This is extra, added to close the gap the Pest rule leaves.
- **What it reports,** outside `App\Repositories` and `App\Models`:
  - static calls on a model (`User::query()`);
  - save, update or delete calls on a model instance;
  - any call on an Eloquent builder, a query builder or a relation.
- **Limit:** a value PHPStan can't narrow to a model, such as `$request->user()`, which is typed as `Authenticatable`, isn't caught.

**`backend/tests/PHPStan/*`.** Tests for the two rules, using PHPStan's `RuleTestCase` against fixture files. A check that is never tested can quietly stop working.

**`backend/phpunit.xml`**
- It gains `Arch` and `PHPStan` test suites.
- It sets `memory_limit=1G`, because PHPStan's `RuleTestCase` ran out of PHP's default 128M.

**`backend/composer.json` (`autoload-dev`).** It maps the `Docrag\PHPStan\` namespace to `phpstan/` and adds the fixtures to the classmap, so PHP can find the rule classes. These are dev-only, so CI installs dev dependencies.

### Claude Code configuration

**`.claude/settings.json`, `permissions.deny`.** These rules stop Claude Code from running these actions at all, whatever mode it is in:
- reading `.env` files at any depth;
- `git reset --hard`;
- `git clean`;
- `git push --force`, `git push -f` and `git push --force-with-lease`;
- `rm -rf` and `rm -fr`.

Each command appears in two forms: bare, like `Bash(git clean)`, and with arguments, like `Bash(git clean *)`.

The plan mentions your existing block hooks (`rm`, `DROP TABLE`, docker compose) and SDD commands in `.claude/`. There was no `.claude/` folder in this repo, and no such hooks in `~/.claude`. So there was nothing to merge and I created none. If they live somewhere else, tell me and I'll integrate them.

**`.claude/hooks/php-edit-check.sh` (PostToolUse on Edit, Write and MultiEdit)**
- **When it runs:** after Claude edits a file. It only acts on `.php` files under `backend/`.
- **What it does:** runs Pint (formats the file in place), then PHPStan on that file. Our custom rules apply too.
- **On failure:** it prints the error to stderr and exits with code 2, and Claude Code treats that as "go back and fix this".
- **Docker:** PHP exists only inside the `app` container, so the hook runs `docker compose exec -T app …`. If the stack isn't up, it says so and exits 2.

**`.claude/hooks/php-stop-check.sh` (Stop)**
- **When it runs:** when Claude tries to finish its turn.
- **What it does:** runs the whole Pest suite: feature, arch and PHPStan-rule tests.
- **On failure:** it prints the last 40 lines to stderr and exits 2, so Claude must keep working.
- **No infinite loop:** it reads `stop_hook_active` from the hook input. If Claude is already continuing because of an earlier Stop block, it exits 0.

**`CLAUDE.md` (21 lines).** It keeps your existing first line about foundations. It adds only what isn't in the code:
- the three check commands;
- the architecture rules in one paragraph;
- the definition of done.

### CI and branch protection

**`.github/workflows/ci.yml`, job `php`**
- **When it runs:** on every PR, and on pushes to `main`.
- **Setup:**
  - a `pgvector/pgvector:0.8.2-pg18-trixie` Postgres service (the same image as compose) with a `docrag_test` database;
  - `setup-php` 8.4 with the extensions from foundations;
  - a Composer cache keyed on `composer.lock`.
- **Steps:** `composer install`, then `pint --test`, PHPStan and Pest.

**Branch protection on `main`**
- Set with `gh api`. The status check `php` must pass before a PR can merge.
- `enforce_admins` is **off**, so you, as the repo admin, can still override in an emergency, and push F004 directly if you choose. Turn it on to make the rule absolute for everyone:

```bash
gh api -X POST repos/JonasJiunchetti/docrag-chat/branches/main/protection/enforce_admins
```

## Commands and real output

### Local, inside the `app` container (`docker compose exec -T -w /var/www/backend app …`)

```text
$ vendor/bin/pint --test

  ...........................................................................

  ──────────────────────────────────────────────────────────────────── Laravel  
    PASS   .......................................................... 75 files  

exit=0
```

```text
$ vendor/bin/phpstan analyse --no-progress --memory-limit=1G
Note: Using configuration file /var/www/backend/phpstan.neon.

 [OK] No errors                                                                 

exit=0
```

```text
$ vendor/bin/pest --colors=never

   PASS  Tests\Unit\ExampleTest
  ✓ it runs the unit suite

   PASS  Tests\Arch\ArchitectureTest
  ✓ controllers do not use the DB facade or query builders               0.08s  
  ✓ services do not depend on Illuminate\Http                            0.07s  
  ✓ only repositories use the DB facade or query builders                0.05s  
  ✓ no debugging helpers are left in the code                            0.01s  
  ✓ preset → php                                                         0.01s  

   PASS  Tests\PHPStan\ConstructorInjectionOnlyRuleTest
  ✓ it reports collaborators received as method arguments                0.55s  
  ✓ it allows constructor injection and http inputs                      0.01s  
  ✓ it ignores classes outside the checked namespaces

   PASS  Tests\PHPStan\NoQueriesOutsideRepositoriesRuleTest
  ✓ it reports queries in a controller                                   0.05s  
  ✓ it allows queries inside a repository                                0.01s  

   PASS  Tests\Feature\Auth\CreateAdminCommandTest
  ✓ it creates an active admin who can log in                            0.17s  
  ✓ it refuses an email that already exists                              0.02s  
  ✓ it refuses a weak or unconfirmed password with dataset "too short"   0.01s  
  ✓ it refuses a weak or unconfirmed password with dataset "mismatch"    0.01s  

   PASS  Tests\Feature\Auth\LoginTest
  ✓ it serves the csrf cookie under /api                                 0.01s  
  ✓ it logs in an active user and returns their profile                  0.02s  
  ✓ it matches the email regardless of case                              0.01s  
  ✓ it never exposes password fields                                     0.01s  
  ✓ it rejects wrong password, unknown email and deactivated account wi… 0.62s  
  ✓ it validates the login fields                                        0.01s  
  ✓ it throttles after five failed attempts and recovers after a succes… 1.02s  
  ✓ it clears the failed-attempt counter after a successful login        0.83s  

   PASS  Tests\Feature\Auth\PasswordTest
  ✓ it changes the password, keeping this session and ending the others  0.23s  
  ✓ it rejects a wrong current password                                  0.02s  
  ✓ it rejects short or unconfirmed new passwords with dataset "too sho… 0.01s  
  ✓ it rejects short or unconfirmed new passwords with dataset "not con… 0.02s  

   PASS  Tests\Feature\Auth\SessionTest
  ✓ it ends the session on logout                                        0.05s  
  ✓ it returns 401 json for guests on the current-user route             0.01s  
  ✓ it returns 401 json instead of a redirect without an Accept header   0.01s  
  ✓ it keeps only the public routes open to guests                       0.01s  
  ✓ it rejects a user who was deactivated after logging in               0.02s  

   PASS  Tests\Feature\Documents\DocumentLibraryTest
  ✓ it answers 401 to guests with dataset "list"                         0.02s  
  ✓ it answers 401 to guests with dataset "upload"                       0.02s  
  ✓ it answers 401 to guests with dataset "delete"                       0.01s  
  ✓ it answers 403 to employees and changes nothing with dataset "list"  0.02s  
  ✓ it answers 403 to employees and changes nothing with dataset "uploa… 0.01s  
  ✓ it answers 403 to employees and changes nothing with dataset "delet… 0.01s  
  ✓ it stores an allowed file as processing and returns it with dataset… 0.02s  
  ✓ it stores an allowed file as processing and returns it with dataset… 0.02s  
  ✓ it stores an allowed file as processing and returns it with dataset… 0.02s  
  ✓ it stores an allowed file as processing and returns it with dataset… 0.02s  
  ✓ it stores an allowed file as processing and returns it with dataset… 0.02s  
  ✓ it rejects a file that is not an allowed format, too large, or whos… 0.02s  
  ✓ it rejects a file that is not an allowed format, too large, or whos… 0.02s  
  ✓ it rejects a file that is not an allowed format, too large, or whos… 0.02s  
  ✓ it rejects a file that is not an allowed format, too large, or whos… 0.02s  
  ✓ it rejects a file that is not an allowed format, too large, or whos… 0.01s  
  ✓ it rejects a file that is not an allowed format, too large, or whos… 0.01s  
  ✓ it rejects a file that is not an allowed format, too large, or whos… 0.01s  
  ✓ it accepts a file of exactly 20 MB                                   0.02s  
  ✓ it rejects byte-identical content under any name and names the exis… 0.02s  
  ✓ it maps a concurrent identical upload to the same 422 and keeps no…  0.02s  
  ✓ it blocks a duplicate of a failed document until it is deleted       0.02s  
  ✓ it lists every document newest first with status, reason and upload… 0.02s  
  ✓ it deletes a document and its stored file, and the same file can be… 0.04s  
  ✓ it deletes a document and its stored file, and the same file can be… 0.03s  
  ✓ it deletes a document and its stored file, and the same file can be… 0.02s  
  ✓ it deletes a document whose file is already missing                  0.02s  
  ✓ it answers 404 for an unknown document                               0.01s  

   PASS  Tests\Feature\ExampleTest
  ✓ it answers the api ping route                                        0.02s  
  ✓ it answers the framework health route                                0.01s  

   PASS  Tests\Feature\Users\UserManagementTest
  ✓ it answers 401 to guests with dataset "list"                         0.01s  
  ✓ it answers 401 to guests with dataset "create"                       0.01s  
  ✓ it answers 401 to guests with dataset "update"                       0.01s  
  ✓ it answers 401 to guests with dataset "reset"                        0.01s  
  ✓ it answers 401 to guests with dataset "deactivate"                   0.01s  
  ✓ it answers 401 to guests with dataset "reactivate"                   0.01s  
  ✓ it answers 403 to employees and changes nothing with dataset "list"  0.01s  
  ✓ it answers 403 to employees and changes nothing with dataset "creat… 0.01s  
  ✓ it answers 403 to employees and changes nothing with dataset "updat… 0.02s  
  ✓ it answers 403 to employees and changes nothing with dataset "reset… 0.02s  
  ✓ it answers 403 to employees and changes nothing with dataset "deact… 0.01s  
  ✓ it answers 403 to employees and changes nothing with dataset "react… 0.02s  
  ✓ it lists all users with role and state                               0.01s  
  ✓ it creates an active user who can log in with the temporary passwor… 0.02s  
  ✓ it rejects invalid creation input without creating anything with da… 0.01s  
  ✓ it rejects invalid creation input without creating anything with da… 0.01s  
  ✓ it rejects invalid creation input without creating anything with da… 0.01s  
  ✓ it rejects invalid creation input without creating anything with da… 0.01s  
  ✓ it rejects invalid creation input without creating anything with da… 0.01s  
  ✓ it edits another user                                                0.02s  
  ✓ it rejects invalid edits without changing anything with dataset "du… 0.02s  
  ✓ it rejects invalid edits without changing anything with dataset "in… 0.02s  
  ✓ it lets an admin save their own record without changing the role     0.01s  
  ✓ it refuses to let an admin change their own role                     0.01s  
  ✓ it resets a password and ends the user's sessions                    0.22s  
  ✓ it rejects a short reset password                                    0.02s  
  ✓ it deactivates a user: no login, no session, stored sessions droppe… 0.22s  
  ✓ it reactivates a user who can then log in again                      0.02s  
  ✓ it refuses to let an admin deactivate themselves                     0.01s  
  ✓ it returns 404 for an unknown user                                   0.01s  

  Tests:    92 passed (411 assertions)
  Duration: 5.59s

exit=0
```

### CI on PR #1 ([run 46291409758](https://github.com/JonasJiunchetti/docrag-chat/actions/runs/46291409758)): `php` passed in 42s

Step results (`gh run view 46291409758 --json jobs`):

```text
Set up job: success
Initialize containers: success
Run actions/checkout@v4: success
Run shivammathur/setup-php@v2: success
Get composer cache directory: success
Run actions/cache@v4: success
Install dependencies: success
Prepare environment: success
Pint: success
PHPStan: success
Pest: success
Post Run actions/cache@v4: success
Post Run actions/checkout@v4: success
Stop containers: success
Complete job: success
```

Pint, PHPStan and the Pest summary from the job log:

```text
vendor/bin/pint --test

  ...........................................................................

  ──────────────────────────────────────────────────────────────────── Laravel  
    PASS   .......................................................... 75 files  

vendor/bin/phpstan analyse --no-progress --memory-limit=1G
Note: Using configuration file /home/runner/work/docrag-chat/docrag-chat/backend/phpstan.neon.

 [OK] No errors                                                                 

[Pest: 91 test lines omitted here; full log in the run]
   WARN  Tests\PHPStan\ConstructorInjectionOnlyRuleTest
  ! it reports collaborators received as method arguments → file_get_co… 2.17s  
  Tests:    1 warning, 91 passed (411 assertions)
  Duration: 8.93s
```

**Known warning.** CI shows `1 warning, 91 passed` where the local run shows `92 passed`.
- **The cause** is in PHPStan itself. On a cold cache (a fresh CI runner), it tries `@file_get_contents(/tmp/phpstan-tests/cache/directory-listings.bin)` before the file exists. PHPUnit reports that suppressed warning against the first `RuleTestCase` test.
- **Reproduced locally** by deleting the cache:

```text
$ rm -r /tmp/phpstan-tests; vendor/bin/pest --colors=never --display-warnings tests/PHPStan

   WARN  Tests\PHPStan\ConstructorInjectionOnlyRuleTest
  ! it reports collaborators received as method arguments → file_get_co… 1.60s  
  ✓ it allows constructor injection and http inputs                      0.15s  
  ✓ it ignores classes outside the checked namespaces

   PASS  Tests\PHPStan\NoQueriesOutsideRepositoriesRuleTest
  ✓ it reports queries in a controller                                   0.46s  
  ✓ it allows queries inside a repository                                0.01s  
  ────────────────────────────────────────────────────────────────────────────  
   WARNINGS  Tests\PHPStan\ConstructorInjectionOnlyRuleTest > it reports col…   
  file_get_contents(/tmp/phpstan-tests/cache/directory-listings.bin): Failed to open stream: No such file or directory

  at phar://vendor/phpstan/phpstan/phpstan.phar/src/File/DirectoryWalker.php:256
    252▕         $file = $this->getListingsFile();
    253▕         if ($file === null) {
    254▕             return;
    255▕         }
  ➜ 256▕         $contents = @file_get_contents($file);
    257▕         if ($contents === \false) {
    258▕             return;
    259▕         }
    260▕         $data = @unserialize($contents, ['allowed_classes' => \false]);

      [2m+10 vendor frames [22m
  11  /tmp/phpstan-tests/cache/nette.configurator/Container_1eea0694a5.php:9959


  Tests:    1 warning, 4 passed (5 assertions)
  Duration: 2.42s

exit=0
```

- **Effect:** the test still runs and its assertions pass. The job's exit code is 0.
- **Not hidden:** I didn't silence it with a PHPUnit config flag, because that would be weakening a check. Two options:
  1. Leave it and keep an eye on PHPStan updates.
  2. Pre-create the cache in the test bootstrap, which is a small workaround.

  Your call.

## Exit check: a planted query in a controller

On the scratch branch `scratch-controller-query`, `DocumentController::index()` was changed to query directly:

```diff
--- a/backend/app/Http/Controllers/DocumentController.php
+++ b/backend/app/Http/Controllers/DocumentController.php
@@ -19,7 +19,7 @@ public function index(Request $request): AnonymousResourceCollection
     {
         abort_unless($request->user()->can('viewAny', Document::class), 403);
 
-        return DocumentResource::collection($this->library->all());
+        return DocumentResource::collection(Document::query()->latest()->get());
     }
```

**1. The edit hook blocks it (exit 2).** I ran the hook with the same JSON Claude Code sends after an Edit. This session's project folder is the main checkout, so the worktree's hooks don't fire for my own edits and I fed the input by hand:

```text
$ echo '{"hook_event_name":"PostToolUse","tool_name":"Edit","tool_input":{"file_path":"<worktree>/backend/app/Http/Controllers/DocumentController.php"}}' | CLAUDE_PROJECT_DIR=<worktree> .claude/hooks/php-edit-check.sh; echo "exit=$?"
php-edit-check: PHPStan found errors in app/Http/Controllers/DocumentController.php. Fix them before continuing.
Note: Using configuration file /var/www/backend/phpstan.neon.
/var/www/backend/app/Http/Controllers/DocumentController.php:22:Call to Illuminate\Database\Eloquent\Builder::get() outside a repository. Only classes in App\Repositories query the database.
/var/www/backend/app/Http/Controllers/DocumentController.php:22:Call to Illuminate\Database\Eloquent\Builder::latest() outside a repository. Only classes in App\Repositories query the database.
/var/www/backend/app/Http/Controllers/DocumentController.php:22:Static call App\Models\Document::query() on an Eloquent model outside a repository. Only classes in App\Repositories query the database.
exit=2
```

**2. CI fails on a draft PR.** Draft [PR #2](https://github.com/JonasJiunchetti/docrag-chat/pull/2), [run 46291470667](https://github.com/JonasJiunchetti/docrag-chat/actions/runs/46291470667): `php` failed in 34s at the PHPStan step, and Pest was skipped.

```text
Set up job: success
Initialize containers: success
Run actions/checkout@v4: success
Run shivammathur/setup-php@v2: success
Get composer cache directory: success
Run actions/cache@v4: success
Install dependencies: success
Prepare environment: success
Pint: success
PHPStan: failure
Pest: skipped
Post Run actions/cache@v4: skipped
Post Run actions/checkout@v4: success
Stop containers: success
Complete job: success
```

```text
##[group]Run vendor/bin/phpstan analyse --no-progress --memory-limit=1G
vendor/bin/phpstan analyse --no-progress --memory-limit=1G
##[endgroup]
Note: Using configuration file /home/runner/work/docrag-chat/docrag-chat/backend/phpstan.neon.
##[error]Call to Illuminate\Database\Eloquent\Builder::get() outside a repository. Only classes in App\Repositories query the database.
##[error]Call to Illuminate\Database\Eloquent\Builder::latest() outside a repository. Only classes in App\Repositories query the database.
##[error]Static call App\Models\Document::query() on an Eloquent model outside a repository. Only classes in App\Repositories query the database.
 ------ ----------------------------------------------------------------------- 
  Line   app/Http/Controllers/DocumentController.php                            
 ------ ----------------------------------------------------------------------- 
  22     Call to Illuminate\Database\Eloquent\Builder::get() outside a          
         repository. Only classes in App\Repositories query the database.       
         🪪  docrag.noQueriesOutsideRepositories                                
  22     Call to Illuminate\Database\Eloquent\Builder::latest() outside a       
         repository. Only classes in App\Repositories query the database.       
         🪪  docrag.noQueriesOutsideRepositories                                
  22     Static call App\Models\Document::query() on an Eloquent model outside  
         a repository. Only classes in App\Repositories query the database.     
         🪪  docrag.noQueriesOutsideRepositories                                
 ------ ----------------------------------------------------------------------- 


 [ERROR] Found 3 errors                                                         

##[error]Process completed with exit code 1.
```

With branch protection on, `gh pr view 2 --json mergeStateStatus` returned `{"mergeStateStatus":"BLOCKED","state":"OPEN"}`.

**3. Cleanup.** `gh pr close 2 --delete-branch` closed the PR and deleted the branch locally and on GitHub. `git ls-remote --heads origin scratch-controller-query` now returns nothing.

**Other hook cases**, run by the executor that wrote the hooks:

| Input | Exit code |
|-------|-----------|
| A clean `.php` file | 0 |
| `README.md` | 0 |
| A `.php` file outside `backend/` | 0 |
| Stop with `stop_hook_active: true` | 0 (Pest not run) |
| Stop with a green suite | 0 |
| Stop with a planted failing test | 2 |

The failing-test case printed the tail ending `FAILED Tests\Unit\PlantedFailureTest > planted failure … Tests: 1 failed, 92 passed (412 assertions)`.

## Decisions and why

### Repo and process

- **Clean worktree from `origin/main`.** Your uncommitted F004 work in the main checkout is untouched, so it can go into its own PR.
- **Subject-based names.** The branch and this report are named after the subject, not "week 1", as you asked.
- **CI change in foundations.** It was locked as "None for now". You approved changing it, and it's logged in foundations §13.
- **`docs/build/` stays out of the commits.** Only this report is committed. The plan files are still untracked in your main checkout, and committing them here would clash with those copies when you pull.

### Checks

- **PHPStan level 6, not 5.** Foundations lock it, and the plan says never to lower a threshold.
- **Refactor before enforcing.** The existing code broke the rules: controllers and `DocumentLibrary` queried directly, and `UserController` called `DB::table`. You chose to refactor in this block, not to add a baseline.
- **The "no models in controllers" rule** is done by PHPStan, not Pest. Pest can't separate route binding from queries (explained above).

### CI and protection

- **No `poppler-utils` in CI yet.** Nothing on this branch calls `pdftotext`. When F004 lands, add it if its tests run it for real.
- **`enforce_admins` off.** Explained above, with the one-line command to turn it on.

## What I couldn't do or left open

- **Your block hooks.** The `rm`, `DROP TABLE` and docker compose hooks and the SDD commands mentioned in the plan weren't found, so they aren't integrated.
- **Hook test was simulated.** The hook was tested by piping the real hook JSON to it. Claude Code didn't fire it live, because this session's project folder is the main checkout. It fires live in any session opened in the repo once this PR merges.
- **Cold-cache warning.** The CI warning described above is still open, waiting on your choice.
