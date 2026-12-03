<?php

/*
 * Chat settings (specs/architecture.md "Retrieval").
 * The retrieval values are an assumption until F008 measures them on real questions.
 */
return [
    // At most this many passages are retrieved for one question.
    'retrieval_top_k' => 5,

    // Passages whose cosine similarity to the question is below this are dropped (0–1).
    'retrieval_min_similarity' => 0.55,
];
