<?php

declare(strict_types=1);

namespace PdfLib\Archive;

/**
 * How an attached file relates to the document (/AFRelationship).
 */
enum AttachmentRelationship: string
{
    /** The original from which the document was made. */
    case Source = 'Source';

    /** Data shown in the document, for example the figures behind a chart. */
    case Data = 'Data';

    /** The same content in another form, for example an invoice as XML. */
    case Alternative = 'Alternative';

    case Supplement = 'Supplement';

    case Unspecified = 'Unspecified';
}
