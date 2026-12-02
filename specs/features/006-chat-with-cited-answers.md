# F006: Chat with cited, streamed answers

## Status
proposed

## Source
- Milestone M3 (Conversational answers with citations) in [`../product.md`](../product.md): "asks a question, then follow-ups that keep context, and gets structured answers in their own language citing source passages (or 'not found')".
- Quality requirements: answers only from the documents, with citations; "not found" instead of guessing; direct answer first; language follows the question.
- Owner decisions (2026-12-01): answers stream over SSE; citations are inline markers plus the passage text; conversations are visible only to their owner.

## Objective
A logged-in employee (or admin) asks a question in the chat, sees the answer appear as it is generated, and gets numbered citations showing the exact passages used, or a clear "not found in the documents". Follow-up questions in the same conversation keep context. Every exchange is saved to the conversation.

## Scope
- Included: the `conversations` and `messages` tables; starting a conversation; sending a question and receiving a streamed answer; follow-ups with context; the grounded prompt; citation parsing and storage (passage snapshot); "not found"; readable errors for a busy or unavailable provider; a per-user rate limit; the chat page in the SPA (question box, streamed answer, Markdown rendering, citation markers and source list).
- Excluded: the conversation list, reopening and deleting (F007); quality measurement (F008); editing or regenerating answers; feedback buttons; file attachments in chat; sharing conversations; admin access to other users' chats.

## Requirements
- FR-1: `POST /api/conversations` with `{ question }` creates a conversation owned by the current user, titled from the question (truncated to 80 characters), and returns it (`201`). It does not answer yet.
- FR-2: `POST /api/conversations/{conversation}/messages` with `{ question }` (1–2,000 characters) returns `text/event-stream` with `X-Accel-Buffering: no` (foundations Part B "Streaming answers"). Events, in order:
  - `delta`: `{ text }`, zero or more times, the answer as it is generated.
  - `done`: `{ message }`, the saved assistant message with its `citations` and `not_found` flag, after the full answer is saved.
  - or `error`: `{ message }`, a readable sentence, instead of `done`, after which the stream closes.
- FR-3: Retrieval (F005) runs before generation. The search text is the current question plus, for a follow-up, the previous user question in the same conversation ([architecture "Retrieval"](../architecture.md)).
- FR-4: The prompt holds: fixed instructions (answer only from the passages; answer in the language of the question; direct answer first, then supporting detail; cite passages with `[n]` markers; if the passages do not contain the answer, say so plainly and cite nothing), the numbered passages, the last 3 question/answer pairs of the conversation (answers truncated) and the question. Its size is capped by the token budget in `config/chat.php` ([architecture "Prompt and token budget"](../architecture.md)).
- FR-5: When retrieval returns no passages, the model is still called with no passages and the instruction to say the documents don't contain the answer, so the "not found" reply comes in the question's language.
- FR-6: When generation ends, the server parses the `[n]` markers. Only markers that match a passage that was sent become citations, renumbered 1..m in order of first appearance in the text, with the text's markers rewritten to match. An answer with no valid marker is saved with `not_found = true` and no citations.
- FR-7: The user question and the assistant answer are saved together, in one transaction, only after the full answer has been generated. Each citation stores a snapshot: number, `document_id` (nullable; set to null when the document is later deleted), `document_name`, `page`, and the passage `content`. If generation fails or the client disconnects, nothing is saved, and the user can send the question again.
- FR-8: Only the conversation's owner can post to it. Any other user, admins included, gets `404`. Every route is inside the authenticated group (`auth:sanctum` + active user) and CSRF-protected.
- FR-9: Per-user rate limit: 6 questions per minute. Over it, the request gets a JSON `429` before any stream starts ("You're asking too fast. Wait a moment and try again.").
- FR-10: Provider failures, whether embedding (F005) or generation (Groq): a rate limit or unavailability produces an `error` event "The assistant is busy right now. Try again in a minute."; a rejected API key produces "The assistant is not configured correctly. Tell an administrator." Raw provider errors are never sent to the client. If the failure happens before the stream starts, the same messages go out as JSON `503`.
- FR-11: The SPA's home page (`/`) is the chat for every logged-in user. "New conversation" starts empty. The first question creates the conversation (FR-1) and then posts it (FR-2), and the URL becomes `/c/:id`. The SPA reads the stream with `fetch` + `ReadableStream`, sending the XSRF token like the existing API client. While a stream is open the input is disabled and a stop button aborts it (the answer isn't saved, by FR-7).
- FR-12: Answers render as Markdown (headings, lists, bold, code; raw HTML disabled). `[n]` markers render as small links to source *n*. Under the answer, the source list shows each citation's number, document name, page (when set) and an expandable passage. A citation whose `document_id` is null shows "document removed".
- FR-13: Logs: one `info` line per answer with conversation id, user id, passages retrieved, citations kept, `not_found`, tokens used (if the SDK reports them) and duration in ms; `warning` on a provider failure with the status. Never the question, answer or passage text.

## Business Rules and Constraints
- Questions, the recent conversation history and retrieved passages go to Groq (foundations Part B "Answer generation"); question text also goes to Gemini for the query embedding. Use non-confidential documents only (foundations §12 #6 and #8).
- Groq's free tier allows about 8,000 tokens/min for the whole organization; the prompt cap and the per-user limit keep one question to about 4–5k tokens.
- Answers come only from retrieved passages. The model is never asked to use general knowledge.
- UI text (buttons, errors) stays in English like the rest of the SPA. Only the answer follows the question's language.

## Acceptance Criteria
- Given an employee and a ready document whose passage answers the question (fake embedder and fake text generator), when they post the question, then the stream emits `delta` events whose text joins into the answer, then a `done` event whose message has one citation with that document's name, page and passage, and both messages are in the database.
- Given the fake generator returns `See [3] and [1].` with passages 1–3 sent, when the answer is saved, then the citations are numbered 1 (old 3) and 2 (old 1), and the saved text reads `See [1] and [2].`
- Given the generator cites `[7]` when only 5 passages were sent and nothing else, when the answer is saved, then it has no citations and `not_found` is true.
- Given retrieval returns nothing, when the question is posted, then the generator is still called with no passages and the saved message has `not_found = true`.
- Given a follow-up in a conversation with prior exchanges, when it is posted, then the search text includes the previous question and the prompt includes at most the last 3 exchanges, within the configured budget.
- Given another user's conversation, when an employee or an admin posts to it, then the response is `404` and nothing is generated.
- Given a guest, when they call either endpoint, then the response is `401`.
- Given an empty question or one over 2,000 characters, when posted, then the response is `422` on `question`.
- Given a user who sent 6 questions in the last minute, when they send a 7th, then the response is `429` and no provider is called.
- Given the generator throws a rate-limit error mid-stream, when the stream ends, then it emitted `error` with the busy message, and no messages were saved.
- Given a cited document that is deleted afterwards, when the conversation's messages are read back, then the citation keeps its name and passage and its `document_id` is null.
- SPA: given the chat page, when the user asks a question (fetch mocked to stream events), then the answer text appears incrementally, the `[1]` marker links to source 1, and expanding source 1 shows the passage.
- SPA: given the stream emits `error`, then the message is shown, the input is enabled again and the question text is kept.

## Dependencies
- F005: passage retrieval.
- F001/F002: authentication, active-user middleware, roles (every role can chat).
- Foundations Part B: Answer generation (LLM), Streaming answers (SSE), Embeddings.
- External: Groq API (`GROQ_API_KEY`), Gemini API (`GEMINI_API_KEY`).

## Technical Approach
- Backend, following [CLAUDE.md](../../CLAUDE.md) and the existing layers:
  - `ConversationController` / `MessageController` (names indicative): Form Requests for validation, a `ConversationPolicy` for ownership (with a `404` for non-owners, as the architecture specifies), and `response()->eventStream()` for FR-2.
  - An `AnswerGenerator` contract (the same seam idea as `Embedder`, so M4 can swap in a local model) with a Groq implementation on `laravel/ai` streaming (`openai/gpt-oss-120b`, model id from `config/chat.php`) and a fake for tests that yields chosen chunks or throws.
  - A chat service builds the prompt, calls retrieval and generation, parses citations and asks the repository to save both messages. It never imports `Illuminate\Http`; the controller adapts its generator of text deltas into SSE events.
  - `ConversationRepository` for all queries (conversations, messages, citations).
  - Rate limit with Laravel's `RateLimiter` as a named limiter on the route.
- Frontend: a `features/chat/` folder: a chat page, a message list, a question form and a source list; a small `lib/` helper for reading an SSE stream from `fetch` (it reuses the XSRF and 419-retry logic of `apiFetch`). Markdown rendering with `react-markdown` (an ordinary library inside the stack, raw HTML off by default). Route `/` and `/c/:id`, plus a "Chat" link in `AppShell`.
- Groq `gpt-oss` options (reasoning effort, max output tokens) are set through the SDK's provider options if it exposes them. Check during implementation.

## Data and API Impact
- New tables (migration-sensitive only in that they're new; no existing data changes):
  - `conversations`: `id`, `user_id` (FK → users, restrict; users are never hard-deleted), `title` (string), `last_message_at` (timestamp), timestamps. Index `(user_id, last_message_at)`.
  - `messages`: `id`, `conversation_id` (FK → conversations, cascade), `role` (`user` | `assistant`, backed enum), `content` (text), `not_found` (bool, default false), timestamps. Index `(conversation_id, id)`.
  - `message_citations`: `id`, `message_id` (FK → messages, cascade), `number` (int), `document_id` (nullable FK → documents, null on delete), `document_name`, `page` (nullable int), `content` (text). Unique `(message_id, number)`.
- New endpoints: `POST /api/conversations`, `POST /api/conversations/{conversation}/messages` (SSE). Both under the existing nginx `/api/` location; no nginx change (foundations).
- New config: `backend/config/chat.php` (model id, top-k and threshold from F005, history turns, token budget, max output tokens, rate limit).
- `backend/.env.example`: `GROQ_API_KEY=` placeholder.

## Testing and Verification
- Feature (Pest, `RefreshDatabase`, fake `Embedder` and fake `AnswerGenerator`, `Http::preventStrayRequests()`): every backend acceptance criterion. SSE responses are read in tests through the streamed response's content and parsed into events.
- Unit: citation parsing and renumbering; prompt building under the token budget (history dropped first, then the lowest-scoring passages).
- Authorization per role (guest, employee, admin, non-owner) for both endpoints.
- Vitest + RTL: the streaming reader (chunks split mid-event), the chat page happy path, the error path, the stop button, citation rendering and "document removed".
- Manual, with real keys and non-confidential documents: ask a question in English and one in Portuguese through `http://localhost:8080`; check that the text streams (not all at once) through nginx, citations open the right passages and a question outside the library answers "not found". Watch `docker compose logs app` for the log lines.
- Commands: Pint, PHPStan and Pest as in [CLAUDE.md](../../CLAUDE.md); `npx eslint .`, `npx prettier --check .`, `npx tsc --noEmit`, `npx vitest run` in `frontend/`.

## Risks and Open Questions
- Groq's free-tier tokens per minute are shared by every user. Two or three users asking at once can hit 429; FR-10 makes that readable, but the pilot group must be small.
- `laravel/ai`'s Groq streaming surface (delta events, token usage, provider options for `gpt-oss`) is confirmed only by the source code (v1.4.2). Verify it before building on it.
- The model may cite badly (markers on the wrong passage) or ignore the language rule. F008 measures it; the prompt is the first lever.
- At most 5 streams at once (php-fpm default, foundations). Enough for a pilot; revisit before wider use.
- Saving only after a complete answer means a broken connection loses the answer. This is accepted for simplicity.
