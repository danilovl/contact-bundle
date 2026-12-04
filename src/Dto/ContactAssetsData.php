<?php declare(strict_types=1);

namespace Danilovl\ContactBundle\Dto;

final readonly class ContactAssetsData
{
    /**
     * @param list<string> $css
     * @param list<string> $js
     */
    public function __construct(
        public array $css,
        public array $js
    ) {}
}
