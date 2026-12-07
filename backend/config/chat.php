<?php

/*
 * Chat settings (specs/architecture.md "Retrieval", "Prompt and token budget").
 * The numbers are assumptions until F008 measures them on real questions.
 */
return [
    // At most this many passages are retrieved for one question.
    'retrieval_top_k' => 5,

    // Passages whose cosine similarity to the question is below this are dropped (0–1).
    'retrieval_min_similarity' => 0.55,

    // Groq model that writes the answers (docs/foundations.md Part B "Answer generation").
    // openai/gpt-oss-20b is the lighter alternative.
    'answer_model' => env('CHAT_ANSWER_MODEL', 'openai/gpt-oss-120b'),

    // Output cap, reasoning included. Keeps one question inside Groq's free-tier tokens per minute.
    'answer_max_output_tokens' => 800,

    // gpt-oss reasoning effort (low | medium | high). Reasoning tokens count against the output cap.
    'answer_reasoning_effort' => 'low',

    // Question/answer pairs of the same conversation sent with a follow-up.
    'history_turns' => 3,

    // Earlier answers are cut to this many characters in the prompt.
    'history_answer_max_chars' => 600,

    // Input budget for one prompt (instructions, passages, history, question), in estimated tokens.
    // History is dropped first, then the lowest-scoring passages.
    'prompt_token_budget' => 4000,

    // Tokens are estimated from characters.
    'chars_per_token' => 4,

    // Questions per user per minute (named rate limiter "chat-questions").
    'questions_per_minute' => 6,
];
