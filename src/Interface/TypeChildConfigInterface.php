<?php

namespace App\Interface;

/**
 * A row of type-scoped config edited by the type-defaults page: a precondition
 * ({@see \App\Entity\ActionTypePrecondition}) attached to an action type key (or
 * the global empty scope). {@see \App\Service\Action\AbstractTypeChildEditService}
 * lists and saves it; the "which condition" field stays on the entity.
 */
interface TypeChildConfigInterface
{
    public function getId(): ?int;

    public function getTypeKey(): string;

    /** @return array<string, mixed>|null */
    public function getParameters(): ?array;

    /** @param array<string, mixed>|null $parameters */
    public function setParameters(?array $parameters): self;
}
