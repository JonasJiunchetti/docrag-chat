<?php

namespace App\Services\Fixtures;

use App\Models\Document;
use App\Repositories\DocumentRepository;
use App\Services\UserService;

class InjectionViolations
{
    public function __construct(private readonly DocumentRepository $documents) {}

    public function repositoryAsArgument(DocumentRepository $documents): void {}

    public function serviceAsArgument(string $name, ?UserService $users): void {}

    public function unionOfCollaborators(DocumentRepository|UserService $either): void {}

    private function privateMethodIsCheckedToo(UserService $users): void {}

    public function allowedInputs(Document $document, string $text, int $id, \Closure $callback): void {}
}
