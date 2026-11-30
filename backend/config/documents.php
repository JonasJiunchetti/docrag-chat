<?php

/*
 * Document processing settings (specs/architecture.md "Document processing").
 * Chunk size and overlap are an assumption until M3 measures retrieval quality;
 * changing them means re-processing every document.
 */
return [
    // Lengths are measured in UTF-8 bytes, which is close to characters for English and Portuguese text.
    'chunk_size' => 1200,
    'chunk_overlap' => 200,

    // Chunks per embedding request (Gemini accepts up to 100 per batch).
    'embedding_batch_size' => 50,

    // gemini-embedding-001 reduced to 768 dimensions; must match the vector(768) column.
    'embedding_model' => 'gemini-embedding-001',
    'embedding_dimensions' => 768,

    // Rows per INSERT when storing chunks.
    'insert_batch_size' => 100,
];
