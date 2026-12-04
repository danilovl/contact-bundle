<?php declare(strict_types=1);

namespace Danilovl\ContactBundle\Dto;

final readonly class ContactTagData
{
    public function __construct(
        public int $id,
        public string $name,
        public int $count
    ) {}
}
