<?php

declare(strict_types=1);

namespace PdfLib\Structure;

/**
 * The logical structure of a document.
 *
 * @see \PdfLib\Document\PdfDocument::enableTagging()
 */
final class StructureTree
{
    private string $language;

    private readonly StructureElement $root;

    /** @var list<StructureElement> Structure of documents that were merged into this one */
    private array $merged = [];

    /**
     * @param string $language Language tag such as "id" or "en-GB"
     */
    public function __construct(string $language)
    {
        $this->language = self::checkLanguage($language);
        $this->root = new StructureElement('Document');
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function setLanguage(string $language): self
    {
        $this->language = self::checkLanguage($language);
        return $this;
    }

    /**
     * Get the element that contains all others.
     */
    public function getRoot(): StructureElement
    {
        return $this->root;
    }

    /**
     * Get the elements to write below the root, those of merged documents last.
     *
     * @return list<StructureElement>
     *
     * @internal
     */
    public function getChildren(): array
    {
        return [$this->root, ...$this->merged];
    }

    /**
     * Put the structure of another document after this one.
     *
     * @internal
     */
    public function append(self $other): void
    {
        foreach ($other->getChildren() as $element) {
            if (in_array($element, $this->getChildren(), true)) {
                continue;
            }
            // Languages are inherited from the document, which is a different one now.
            if ($element->getLanguage() === null && $other->language !== $this->language) {
                $element->setLanguage($other->language);
            }
            $this->merged[] = $element;
        }
    }

    /**
     * @internal
     */
    public static function checkLanguage(string $language): string
    {
        if (preg_match('/^[A-Za-z]{1,8}(-[A-Za-z0-9]{1,8})*$/D', $language) !== 1) {
            throw new \InvalidArgumentException('Language must be a tag such as "id" or "en-GB"');
        }

        return $language;
    }
}
