# F007: Conversation history

## Status
proposed

## Source
- Milestone M3 (Conversational answers with citations) in [`../product.md`](../product.md): "Past conversations are saved and can be reopened".
- Owner decisions (2026-12-01): only the owner sees a conversation; users can reopen and delete their own conversations (no rename).

## Objective
Each user sees a list of their past conversations, reopens one to read it (with its citations) and continue asking, and can delete ones they no longer want.

## Scope
- Included: listing the current user's conversations; reading one conversation with all its messages and citations; deleting one; the SPA sidebar list, reopening at `/c/:id` and the delete action with a confirmation.
- Excluded: renaming, search across conversations, sharing, export, admin access to other users' conversations, automatic retention or expiry.

## Requirements
- FR-1: `GET /api/conversations` returns the current user's conversations only, newest activity first (`last_message_at`, then `id`), each with `id`, `title`, `last_message_at`. Paginated at 50 per page.
- FR-2: `GET /api/conversations/{conversation}` returns the conversation with its messages in order, each assistant message with `not_found` and its citations (number, document name, page, passage, and whether the document still exists).
- FR-3: `DELETE /api/conversations/{conversation}` hard-deletes the conversation, its messages and citations (`204`).
- FR-4: For a conversation the user doesn't own, every endpoint answers `404` (admins included), using the `ConversationPolicy` from F006.
- FR-5: The SPA shows the list in a sidebar on the chat page, with a "New conversation" button at the top. Selecting one opens `/c/:id` with the full history rendered exactly as during the live chat (F006 FR-12), and the question box continues that conversation.
- FR-6: Deleting asks for confirmation, then removes the item from the list. If it was open, the SPA goes back to a new conversation.
- FR-7: After an answer completes in F006, the conversation moves to the top of the list without a page reload.
- FR-8: Opening `/c/:id` for a missing or foreign conversation shows "Conversation not found" with a link to start a new one.

## Business Rules and Constraints
- Conversations are private to their owner. Nothing in this feature lets an admin read another user's chats.
- Deleting is permanent; there is no undo or trash.
- Users are never hard-deleted (architecture "User lifecycle"), so a deactivated user's conversations remain in the database but are unreachable, since that user can't log in.

## Acceptance Criteria
- Given two users with conversations, when user A lists conversations, then only A's appear, newest activity first.
- Given more than 50 conversations, when the list is requested, then the first page has 50 and links to the next.
- Given a conversation with three exchanges and citations, when its owner opens it, then all messages come back in order with their citations and `not_found` flags.
- Given a citation whose document was deleted, when the conversation is opened, then the citation still shows the name and passage and is marked as removed.
- Given another user's conversation id, when an employee or an admin GETs or DELETEs it, then the response is `404` and nothing changes.
- Given its owner deletes a conversation, then the response is `204` and its messages and citations are gone.
- Given a guest, when they call any of these endpoints, then the response is `401`.
- SPA: given a list of conversations, when the user selects one, then the URL becomes `/c/:id` and its history shows with sources.
- SPA: given the user confirms delete on the open conversation, then it disappears from the list and the page shows a new, empty conversation.
- SPA: given an unknown `/c/:id`, then "Conversation not found" appears.

## Dependencies
- F006: the conversation, message and citation tables, `ConversationPolicy`, and the chat page and its message rendering.

## Technical Approach
- Add list, show and destroy actions next to F006's endpoints, with an API Resource per shape (conversation summary, conversation with messages), following `DocumentResource` and `UserResource`.
- Queries in `ConversationRepository`, with messages and citations eager-loaded in one go (no N+1).
- Frontend: a `ConversationList` component in `features/chat/` that reuses the message and source components from F006. The list is refreshed after an answer's `done` event and after a delete.

## Data and API Impact
- No new tables (F006 owns them).
- New endpoints: `GET /api/conversations`, `GET /api/conversations/{conversation}`, `DELETE /api/conversations/{conversation}`.
- Deletes cascade through the F006 foreign keys.

## Testing and Verification
- Feature (Pest, `RefreshDatabase`): every backend acceptance criterion, including authorization per role and owner/non-owner, plus a query-count assertion when loading a conversation (no N+1).
- Vitest + RTL: list rendering, selecting, deleting with confirmation, the not-found page, the list reordering after an answer.
- Manual: hold two conversations, reload the browser, reopen the first and ask a follow-up; delete one.
- Commands as in F006.

## Risks and Open Questions
- No retention policy: conversations grow forever. This is fine for a pilot; revisit with the PRD's later questions.
