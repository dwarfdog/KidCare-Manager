<?php

namespace App\Service\Course;

use App\Entity\CourseReceipt;

final class CourseReceiptExtractorResolver
{
    /** @var CourseTextExtractorInterface[] */
    private readonly array $extractors;

    public function __construct(
        ImageTextExtractor $imageExtractor,
        PdfTextExtractor $pdfExtractor,
        DocxTextExtractor $docxExtractor,
        PlainTextExtractor $plainTextExtractor,
    ) {
        $this->extractors = [$imageExtractor, $pdfExtractor, $docxExtractor, $plainTextExtractor];
    }

    public function resolve(string $mimeType, string $extension): ?CourseTextExtractorInterface
    {
        // Le type lu dans le contenu passe devant le nom du fichier: un PDF nomme « ticket.jpg » reste un
        // PDF. Le nom ne sert que si le type ne dit rien (fichier binaire quelconque, archive).
        foreach ($this->extractors as $extractor) {
            if ($extractor->supports($mimeType, '')) {
                return $extractor;
            }
        }
        foreach ($this->extractors as $extractor) {
            if ($extractor->supports($mimeType, $extension)) {
                return $extractor;
            }
        }

        return null;
    }

    public function sourceFormatFor(string $mimeType, string $extension): string
    {
        $extension = strtolower($extension);

        return match (true) {
            $mimeType === 'application/pdf' => CourseReceipt::SOURCE_PDF,
            str_starts_with($mimeType, 'image/') => CourseReceipt::SOURCE_PHOTO,
            $extension === 'pdf' => CourseReceipt::SOURCE_PDF,
            $mimeType === 'text/plain' || $extension === 'txt' => CourseReceipt::SOURCE_TXT,
            $extension === 'docx' => CourseReceipt::SOURCE_DOCX,
            $extension === 'csv' => CourseReceipt::SOURCE_CSV,
            in_array($extension, ['xlsx', 'xls'], true) => CourseReceipt::SOURCE_XLSX,
            default => CourseReceipt::SOURCE_PHOTO,
        };
    }
}
