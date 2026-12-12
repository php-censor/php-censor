<?php

declare(strict_types=1);

namespace PHPCensor\Helper;

use DOMDocument;
use LibXMLError;
use PHPCensor\Helper\Xml\Utf8CleanFilter;
use SimpleXMLElement;
use Throwable;

use function file_get_contents;
use function libxml_clear_errors;
use function libxml_get_last_error;
use function libxml_use_internal_errors;
use function simplexml_import_dom;
use function simplexml_load_file;
use function sprintf;
use function stream_filter_register;
use function strtr;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Xml
{
    /**
     * @return SimpleXMLElement|null
     */
    public static function loadFromFile($filePath)
    {
        stream_filter_register('xml_utf8_clean', Utf8CleanFilter::class);

        try {
            $xml = simplexml_load_file('php://filter/read=xml_utf8_clean/resource=' . $filePath);
        } catch (Throwable) {
            $xml = null;
        }

        if (!$xml) {
            // from https://stackoverflow.com/questions/7766455/how-to-handle-invalid-unicode-with-simplexml/8092672#8092672
            $oldUse = libxml_use_internal_errors(true);

            libxml_clear_errors();

            $dom = new DOMDocument('1.0', 'UTF-8');

            $dom->strictErrorChecking = false;
            $dom->validateOnParse = false;
            $dom->recover = true;

            $dom->loadXML(strtr(
                file_get_contents($filePath),
                ['&quot;' => "'"] // &quot; in attribute names may mislead the parser
            ));

            /** @var LibXMLError $xmlError */
            $xmlError = libxml_get_last_error();
            if ($xmlError) {
                $warning = sprintf('L%s C%s: %s', $xmlError->line, $xmlError->column, $xmlError->message);
                echo 'WARNING: ignored errors while reading phpunit result, ' . $warning . "\n";
            }

            if (!$dom->hasChildNodes()) {
                new SimpleXMLElement('<empty/>');
            }

            $xml = simplexml_import_dom($dom);

            libxml_clear_errors();
            libxml_use_internal_errors($oldUse);
        }

        return $xml;
    }
}
