# F003: Document library

## Status
done

Approved by the owner on 2026-11-13 and completed the same day. The server upload limits (35M php ini and nginx, foundations change log 2026-11-13) were the last item. A manual check through nginx confirmed: a 19 MB upload returns `201`, a 25 MB upload returns a JSON `422`, and a 40 MB upload returns nginx's `413`.

## Source
- Milestone M2 (Document library) in [`../product.md`](../product.md): "An admin uploads internal documents, sees each listed … and can remove them".

## Objective
An admin builds the company's document library inside the app: uploads files, sees what is in the library and the state of each file, and removes files that should no longer be used. Employees never see this screen; they meet the documents only through answers in M3.

## Scope
- Included: upload one file at a time (PDF, DOCX, TXT, Markdown, at most 20 MB), list all documents with their status, delete a document, reject duplicate content, the admin-only "Documents" page in the SPA.
- Excluded: text extraction, chunking and embedding (F004; until F004 lands, new documents stay `processing`), retrying a failed document (owner decision: delete and re-upload), downloading or previewing files, renaming, folders or tags, bulk upload, per-document or per-group permissions (open question in the PRD), pagination and search, versioning or replacing a file in place.

## Requirements
- FR-1: `POST /api/documents` (multipart, field `file`) stores the file on the private local disk, creates a document with status `processing`, and returns `201` with the document.
- FR-2: Allowed formats are PDF, DOCX, TXT and Markdown (`.md`). Both the extension and the detected MIME type must match an allowed format. Maximum size is 20 MB.
- FR-3: An upload whose SHA-256 content hash matches an existing document is rejected with `422` on the `file` field ("This file is already in the library: <name>"). Nothing is stored.
- FR-4: `GET /api/documents` returns all documents, newest first: id, original name, format, size in bytes, status (`processing` | `ready` | `failed`), failure reason (null unless `failed`), uploaded by (id and name), uploaded at.
- FR-5: `DELETE /api/documents/{id}` deletes the document row, its stored file and everything derived from it (F004's chunks and embeddings), and returns `204`. It works in any status, including `processing`.
- FR-6: Every endpoint above returns `403` to an employee and `401` to a guest.
- FR-7: The SPA shows a "Documents" page to admins only. It has an upload control (file picker with the accepted types), a list with name, format, size, status badge, failure reason when failed, uploader and date, and a delete action with a confirmation dialog. Employees don't see the navigation entry and are redirected away from the URL (same behaviour as F002's Users page).
- FR-8: Upload validation errors (type, size, duplicate) appear next to the upload control, and the list is unchanged.
- FR-9: While an upload is in flight, the control shows progress or a busy state and can't be submitted twice.

## Business Rules and Constraints
- Only admins upload, list and delete ([foundations Part B "Authorization"](../../docs/foundations.md)). Everyone who later chats sees the whole library.
- Files are stored under a generated name; the client filename is kept only as the display name ([foundations Part B "File storage"](../../docs/foundations.md)). The public disk and `storage:link` are never used.
- A deleted document's content hash is freed, so the same file can be uploaded again later. A `failed` document still blocks a duplicate upload until it is deleted (that is how the owner's "delete and re-upload" flow works).
- Deletion is permanent. There is no trash or soft delete.

## Acceptance Criteria
- Given an admin, when they upload a valid PDF, DOCX, TXT or MD file under 20 MB, then the response is `201` and the document appears at the top of the list as `processing`, with their name as uploader.
- Given an admin, when they upload a `.exe`, a file over 20 MB, or a `.pdf` whose content is not a PDF, then the response is `422` on `file` and no row or stored file is created.
- Given a document already in the library, when an admin uploads a byte-identical file (any filename), then the response is `422` naming the existing document, and nothing is stored.
- Given a document, when an admin deletes it, then it disappears from the list, its stored file no longer exists on disk, and uploading the same file again succeeds.
- Given an employee, when they call any endpoint of this feature, then the response is `403`; given no session, `401`.
- Given an employee in the SPA, when they open the Documents URL, then they are redirected away and no Documents link is shown.
- Given an admin in the SPA, when the upload is rejected, then the error message shows beside the upload control.
- Given the stack running behind nginx, when an admin uploads a 25 MB file, then the response is a JSON `422` with the size message on `file` (not an nginx `413`).
- Given an admin in the SPA, when they cancel the delete confirmation, then nothing is deleted.

## Dependencies
- F001 / F002: authenticated route group, `RequireAdmin` route guard, app shell navigation, the `apiFetch` wrapper.
- Foundations Part B: File storage, Authorization.

## Technical Approach
- Follow [`../architecture.md`](../architecture.md) (API conventions, policies, document lifecycle). `DocumentPolicy` is modelled on `backend/app/Policies/UserPolicy.php`; validation goes in a Form Request; responses go through a `DocumentResource`.
- Upload limits per [foundations Part B "File storage"](../../docs/foundations.md): `upload_max_filesize = 35M` and `post_max_size = 35M` in `docker/app/php/dev.ini` and `prod.ini`, and `client_max_body_size 35m` in the `/api/` location of **both** `docker/nginx/dev.conf` and `prod.conf`. Laravel's `max:20480` (20 MB) rule is the check users see. The server limits sit above it, so a 20–35 MB file gets a clean JSON `422` rather than a `413`. Files over 35 MB are stopped by nginx with a `413`.
- Duplicate check: compute SHA-256 of the uploaded temp file before storing it. A unique index on `documents.content_hash` is the final guard, so a race between two uploads also maps to the same `422`.
- Store first, then insert the row inside a try/catch that removes the stored file if the insert fails (no orphan files). Delete removes the row (chunks cascade) and then the file. A missing file at delete time is not an error.
- Dispatching the processing job belongs to F004. F003 leaves a single, clearly named place where the document is created, so F004 adds the dispatch there.
- Frontend: `frontend/src/features/documents/` (page, upload control, list, delete dialog), a route under the existing `RequireAdmin`, and a nav link in `AppShell`. `apiFetch` currently JSON-encodes every body. Extend it so a `FormData` body is passed through untouched with no `Content-Type` header (the browser sets the multipart boundary). This is an additive change; existing callers are unaffected.

## Data and API Impact
- New table `documents`: `id`, `original_name`, `format` (`pdf` | `docx` | `txt` | `md`), `mime_type`, `size_bytes`, `content_hash` (char 64, unique), `storage_path`, `status` (string, backed enum, default `processing`), `failure_reason` (nullable text), `uploaded_by` (FK → `users`, restrict on delete; users are never hard-deleted), `processed_at` (nullable, set by F004), timestamps.
- Endpoints: `GET /api/documents`, `POST /api/documents`, `DELETE /api/documents/{document}`, all inside the authenticated group in `backend/routes/api.php`.
- Config: the php ini upload limits and nginx `client_max_body_size` described above (dev and prod).
- New migration only; no change to existing tables.

## Testing and Verification
- Pest feature tests using `Storage::fake('local')` and `UploadedFile::fake()`: a guest / employee / admin matrix for each endpoint; each allowed format; wrong extension; mismatched MIME; over-size; duplicate content under a different name; delete removes the row and the file; delete of a `processing` document; re-upload after delete.
- Vitest + RTL: admin-only route and nav, upload with a mocked `422` showing the field error, list rendering of each status, delete confirmation (confirm and cancel); an `apiFetch` unit test for `FormData` bodies (no JSON content type, body passed as-is).
- Manual check through nginx: a 19 MB file uploads; a 25 MB file gets a `422` JSON response, not an nginx `413` page; a 40 MB file gets nginx's `413`.
- Config check: `docker compose exec app php -i | grep -E 'upload_max_filesize|post_max_size'` shows `35M` for both.
- Validation commands from [foundations §10](../../docs/foundations.md): `vendor/bin/pint --test`, `vendor/bin/phpstan`, `vendor/bin/pest`, `npx eslint .`, `npx prettier --check .`, `npx tsc --noEmit`, `npx vitest run`, all through `docker compose exec app …`.

## Risks and Open Questions
- MIME detection for `.md` and `.txt` usually reports `text/plain`; the rule must accept `text/plain` (and `text/markdown`) for both. DOCX is detected as `application/vnd.openxmlformats-officedocument.wordprocessingml.document` or sometimes `application/zip`; the implementation must verify which one PHP's `finfo` returns in the container.
- With no pagination, the list assumes hundreds of documents at most. That's fine for M2; revisit if the PRD's open question on library size says otherwise.
