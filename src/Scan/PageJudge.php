<?php

declare(strict_types=1);

namespace ComicReader\Scan;

/** Looks at a page image and says what it is (the second pass). Ollama is the one in use; tests use a fake. */
interface PageJudge
{
    /** A short name for the model, part of the answer cache's key: a new model asks again. */
    public function model(): string;

    public function look(string $imagePath, string $prompt): Answer;
}
