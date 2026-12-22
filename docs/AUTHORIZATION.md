# Security 7.4 — Object authorization

## Model and roles

There is one account type. "Author" means the owner of a particular quest; "player"
means the owner of a particular attempt. These are object relationships, not globally
privileged roles. Users may create and play quests, including their own. No admin
override or edit/delete endpoint is introduced.

| Action/resource | Guest | Quest author (not participant) | Attempt owner | Other authenticated user |
| --- | --- | --- | --- | --- |
| Browse catalog / public quest summary | deny | allow | allow | allow |
| Create a quest for self | deny | allow | allow | allow |
| Start/retrieve own attempt | deny | allow | allow | allow |
| Read another player's attempt | deny | deny | deny | deny |
| Read own attempt | deny | n/a | allow | n/a |
| Answer/finish/review another's attempt | deny | deny | deny | deny |
| Answer/finish/review own attempt | deny | n/a | allow, subject to gameplay rules | n/a |
| View task media of this quest | deny | allow | allow, including after finish | deny |
| View task media of unrelated quest | deny | only if author or participant of that exact quest | only if author or participant of that exact quest | deny |
| View own attempt solutions/correctness | deny | n/a | only after finish | n/a |
| View/update own profile or read own avatar/history | deny | allow | allow | allow |
| Access another profile/avatar/history | deny | deny | deny | deny |

All public catalog summaries are public to *authenticated users*. An author does not
have special access to participants' answers, individual scores, reviews or private
attempts. Aggregate quest ratings remain visible as before. The current product
deliberately reveals solutions after completing **one's own** attempt, including
voluntarily finishing early. This is not a claim of high-stakes exam anti-cheating.

## Enforcement

- Explicit `Gate::policy` mappings live in AppServiceProvider. QuestPolicy,
  AttemptPolicy and TaskPolicy hold object-level access rules.
- Routes use Laravel `can` middleware for object actions and collection/create
  actions, after authentication and model binding and before the controllers or
  Form Request validation. An unauthorized actor receives 403 even with malformed
  answer/rating input. The removed OwnedAttemptRequest's authorization is replaced
  by these route policies, not by trusting validated client input.
- /me routes have no user ID argument. The authenticated session selects the user;
  client-supplied user_id, owner_id, email or paths cannot select another account.
- User::attempts and User::quests relations scope creations to the authenticated
  actor and scope the personal attempt history. The catalog's mine filter derives its
  owner from the session. Collection authorization never authorizes an unscoped query.
- AttemptService keeps the task lookup inside the attempt's quest relation. A task
  belonging to another quest returns 404 even when the actor participates in both.
  Services assume the caller has established the appropriate actor/authorization
  boundary. Preserve that boundary if services gain CLI, queue or other API callers.
- AttemptResource also checks its view policy before loading the private relations,
  and calls viewSolution before emitting solution/is_correct. QuestResource returns
  only the catalog summary. These explicit DTOs are not replaced with unrestricted
  model JSON.
- Media access is checked **before** filesystem existence is tested. Unauthorized
  actors get 403 for a bound task whether or not the file exists. An allowed actor
  receives 404 when media is absent. A nonexistent route-bound object still returns
  404, so valid object IDs may be distinguishable; IDs are not secrets or access
  controls.
- Gameplay state (expired/finished attempt, producing score, rating only after finish)
  is separate from authorization and remains in the existing business logic.

## Tests

```bash
php artisan test --filter=AuthorizationPolicyTest
php artisan test
php artisan route:list --path=api/v1 -vv
```

Regression cases include guests at every protected endpoint; author's and stranger's
attempt ID substitutions; invalid payloads on forbidden attempts; other-quest task
IDs; media for unrelated quests and missing files; spoofed owner IDs; scoped catalog,
history and avatar/profile requests; unauthorized direct resource serialization; and
denial of undefined actions. Tests use SQLite; real deployment access-control and
concurrency reviews remain required for release.

References: [Laravel authorization](https://laravel.com/docs/12.x/authorization),
[OWASP API1:2023 BOLA](https://owasp.org/API-Security/editions/2023/en/0xa1-broken-object-level-authorization/).
