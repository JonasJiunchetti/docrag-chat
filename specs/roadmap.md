# Roadmap

| ID | Feature | Milestone / Brief | Priority | Dependencies | Status | Specification |
|----|---------|-------------------|----------|--------------|--------|---------------|
| F000 | Project scaffold | — | High | None | done | [foundations §14](../docs/foundations.md) |
| F001 | Login and session | M1 | High | F000 | done | [F001](features/001-login-and-session.md) |
| F002 | User management | M1 | High | F001 | done | [F002](features/002-user-management.md) |
| F003 | Document library | M2 | High | F002 | done | [F003](features/003-document-library.md) |
| F004 | Document processing (extract, chunk, embed) | M2 | High | F003 | done | [F004](features/004-document-processing.md) |
| F005 | Passage retrieval | M3 | High | F004 | done | [F005](features/005-passage-retrieval.md) |
| F006 | Chat with cited, streamed answers | M3 | High | F005 | done | [F006](features/006-chat-with-cited-answers.md) |
| F007 | Conversation history | M3 | High | F006 | done | [F007](features/007-conversation-history.md) |
| F008 | Answer quality evaluation | M3 | High | F006 | proposed | [F008](features/008-answer-quality-evaluation.md) |
| F009 | AI fake driver and provider smoke check | small feature (quality gates) | High | F004, F006 | done | [F009](features/009-ai-fake-driver-and-provider-smoke.md) |
| F010 | Mutation testing gate | small feature (quality gates) | High | F004, F006 | withdrawn | [F010](features/010-mutation-testing-gate.md) |
| F011 | End-to-end journeys | small feature (quality gates) | High | F009, F007 | done | [F011](features/011-end-to-end-journeys.md) |

F000 note: TypeScript is pinned to 6.0.x (see foundations change request).
