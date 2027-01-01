<?php

declare(strict_types=1);

namespace PdfLib\Archive;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * A file embedded in a document.
 *
 * @example
 * ```php
 * $document->attachFile(Attachment::fromFile(
 *     'invoice.xml',
 *     'text/xml',
 *     AttachmentRelationship::Alternative,
 * ));
 * ```
 */
final class Attachment
{
    private const MAX_NAME_LENGTH = 255;

    private function __construct(
        private readonly string $name,
        private readonly string $data,
        private readonly string $mimeType,
        private readonly AttachmentRelationship $relationship,
        private readonly ?string $description,
        private readonly ?DateTimeInterface $modificationDate,
    ) {
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name, 'UTF-8') > self::MAX_NAME_LENGTH
            || preg_match('/[\p{Cc}\/\\\\:]/u', $name) === 1 || trim($name, '.') === '') {
            throw new \InvalidArgumentException('Attachment name must be a plain file name in UTF-8');
        }
        if (preg_match('/^[a-z0-9][a-z0-9!#$&^_.+-]{0,62}\/[a-z0-9][a-z0-9!#$&^_.+-]{0,62}$/Di', $mimeType) !== 1) {
            throw new \InvalidArgumentException('Attachment needs a MIME type such as "text/xml"');
        }
        if ($description !== null && !mb_check_encoding($description, 'UTF-8')) {
            throw new \InvalidArgumentException('Attachment description is not valid UTF-8');
        }
    }

    /**
     * Create an attachment from its content.
     *
     * @param string $name File name without directories, UTF-8
     */
    public static function fromString(
        string $name,
        string $data,
        string $mimeType,
        AttachmentRelationship $relationship = AttachmentRelationship::Unspecified,
        ?string $description = null,
        ?DateTimeInterface $modificationDate = null,
    ): self {
        return new self($name, $data, $mimeType, $relationship, $description, $modificationDate);
    }

    /**
     * Create an attachment from a local file.
     *
     * @param string|null $name File name to show, if different from that of the file
     */
    public static function fromFile(
        string $path,
        string $mimeType,
        AttachmentRelationship $relationship = AttachmentRelationship::Unspecified,
        ?string $description = null,
        ?string $name = null,
    ): self {
        $data = !str_contains($path, '://') && is_file($path) ? file_get_contents($path) : false;
        if ($data === false) {
            throw new \RuntimeException("Could not read file: $path");
        }
        $time = filemtime($path);

        return new self(
            $name ?? basename($path),
            $data,
            $mimeType,
            $relationship,
            $description,
            $time === false ? null : (new DateTimeImmutable('@' . $time)),
        );
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getData(): string
    {
        return $this->data;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function getRelationship(): AttachmentRelationship
    {
        return $this->relationship;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getModificationDate(): ?DateTimeInterface
    {
        return $this->modificationDate;
    }
}
