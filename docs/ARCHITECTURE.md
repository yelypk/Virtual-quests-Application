# Architecture

## Design

The application is a modular monolith rather than two separate backend services. Laravel owns all persistence, authentication, authorization, grading, timestamps and scoring. React owns rendering, form state, and interaction.

```text
frontend/src
  app/                  Router, layout, providers
  features/auth/        Authentication and session context
  features/quests/      Catalogue, quest builder
  features/attempts/    Timer, task navigation, results
  features/profile/     Profile, history, created quests
  shared/               Typed API client and contracts

backend/
  app/Http/Controllers  HTTP transport
  app/Http/Requests     Input validation
  app/Http/Resources    Explicit response contracts
  app/Services          Quest creation, grading, attempt lifecycle
  app/Models            Eloquent persistence
  app/Enums             Domain answer types
  database/migrations   Portable relational schema
  routes/web.php        Versioned same-origin API
  tests/Feature         Integration tests
```

```mermaid
erDiagram
  USERS ||--o{ QUESTS : creates
  QUESTS ||--|{ TASKS : contains
  USERS ||--o{ ATTEMPTS : performs
  QUESTS ||--o{ ATTEMPTS : attempted
  ATTEMPTS ||--o{ ANSWERS : records
  TASKS ||--o{ ANSWERS : answered
```

An attempt is unique per (user, quest), including completed attempts. The task solution is stored on the task, not on the per-user answer. Media paths are private and only served to the quest creator or users who started an attempt. Task data is immutable after publication in this iteration, ensuring a user's answer cannot suddenly refer to a materially changed task.

## API (all paths prefixed with /api/v1)

Responses return `data` for individual resources; lists return `data` and pagination metadata. Errors use Laravel's JSON validation format.

| Method | Route | Description |
| --- | --- | --- |
| GET | /csrf | Session-specific CSRF token |
| POST | /register | name, email, password |
| POST | /login | email, password |
| POST | /logout | Invalidate session |
| GET | /me | Current user |
| POST | /me | name, optional avatar (multipart) |
| GET | /me/avatar | Current user's private avatar |
| GET | /me/attempts?page=1 | Attempt history |
| GET | /quests?search=&sort=rating&page=1&mine=0 | Quest catalogue |
| POST | /quests | Quest with ordered tasks, JSON or multipart |
| GET | /quests/{id} | Quest metadata (no correct answers) |
| POST | /quests/{id}/attempt | Start or resume; server sets clock |
| GET | /attempts/{id} | Own attempt; finalizes expired attempts |
| PUT | /attempts/{id}/answers/{taskId} | JSON value; validate and grade server-side |
| POST | /attempts/{id}/finish | Idempotent finish; calculate score |
| PUT | /attempts/{id}/review | Rating 1–5 and optional review |
| GET | /tasks/{id}/media | Authenticated media access |

Example of quest creation with no uploaded file:

```json
{
  "title": "Geography",
  "description": "Find the correct answer",
  "time_limit_seconds": 300,
  "tasks": [
    {
      "title": "Capital",
      "question": "What is the capital of Ukraine?",
      "answer_type": "choice",
      "options": ["Kyiv", "Odesa"],
      "solution": { "value": "Kyiv" }
    }
  ]
}
```

For multipart, use nested keys such as `tasks[0][solution][value]` and `tasks[0][media]`. Supported media: JPEG, PNG, WebP, MP4, WebM, up to 20 MiB per file, subject to the total request size limit. A quest can contain 1–30 tasks. Time limits are 10–86,400 seconds. Task positions are derived on the server from input order.

| Answer type | Stored solution | Submitted answer value |
| --- | --- | --- |
| choice | {"value":"Kyiv"} | "Kyiv" |
| text | {"value":"hello"} | "Hello" |
| boolean | {"value":false} | false (JSON boolean) |
| image_point | {"x1":0.1,"y1":0.1,"x2":0.6,"y2":0.7} | {"x":0.3,"y":0.4} |

Image points are normalized to [0, 1] so the same answer works at different rendered image sizes. Text answers compare case-insensitively and ignore outer whitespace. The original negative-marking intention is preserved, fixing integer division: score = max(0, correct - incorrect) / task_count × 10; unanswered tasks do not count as incorrect. Solutions and correctness are only returned after finalization. Users can revise saved answers while an attempt is open.

## Legacy mapping

| Original | New |
| --- | --- |
| QuestModel | Quest |
| QuestTaskModel (mixed media/question enum) | Task + separate media/answer types |
| OngoingQuestModel, UserCompletedQuest | Attempt (finished_at null or set) |
| OngoingTasks | Answer |
| UserModel | User |
| StartQuestController, UserQuestTimer | AttemptService |
| Java repositories + duplicate Python models | Eloquent relationships and migrations |
| Redux service instances with hard-coded host | Shared typed API adapter |

The old backend accepted client-supplied start times, correctness and score-related values; the rewrite does not trust them. Creating a quest and its tasks uses one database transaction; file writes are cleaned up on failure. Attempt changes lock the attempt row when using PostgreSQL. SQLite is used for the unit-style integration environment, not for production concurrency claims.

## Remaining work / explicit scope boundaries

This is a functioning rewrite of the core workflow, not a drop-in replacement for the old deployment. Before migration into production:

- Inspect and rotate any credentials previously committed to Git (removing them from the new branch does not erase Git history).
- Export and map old PostgreSQL rows, UUID references, password hashes and media using a dedicated import. The migration is not attempted without the actual database schema/export and a backup.
- Reintroduce OAuth, email confirmation/password reset, author ranking and public review lists if required. The new review is saved and affects quest rating, but only appears to its author in their result view.
- Decide moderation, archival/deletion and editing policy. Published tasks are immutable for now.
- Add deployment, PostgreSQL concurrency and browser end-to-end tests. The old prototype's WebSocket broadcast is not used; the client receives real-time updates to its own saved answers via request responses and expiration is finalized on attempt access or profile history.
