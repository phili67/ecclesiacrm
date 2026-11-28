<?php

namespace EcclesiaCRM\Utils;

use EcclesiaCRM\Bootstrapper;
use EcclesiaCRM\dto\SystemConfig;
use \DateTime;

class InputUtils
{    

    // Liste corrigée : tag => attributs autorisés
    // iframe retiré (vecteur XSS majeur, voir explication précédente)
    // video conservé mais avec attributs strictement limités
    private static $AllowedHTMLTags = [
        'br'         => [],
        'hr'         => [],
        'a'          => ['href', 'title'],
        'b'          => [],
        'i'          => [],
        'u'          => [],
        'h1' => [], 'h2' => [], 'h3' => [], 'h4' => [], 'h5' => [], 'h6' => [],
        'pre'        => [],
        'address'    => [],
        'img'        => ['src', 'alt', 'width', 'height'],
        'table'      => ['width', 'height'],
        'colgroup' => [], 'col' => ['width', 'height'],
        'td' => ['width', 'height', 'colspan', 'rowspan'], 'tr' => [], 'th' => ['width', 'height', 'colspan', 'rowspan'], 'thead' => [], 'tbody' => [], 'caption' => [],
        'ol' => [], 'li' => [], 'ul' => [],
        'p'          => [],
        'sub' => [], 'sup' => [],
        's'          => [],
        'span'       => [],
        'blockquote' => [],
        'div'        => [],
        'small' => [], 'big' => [],
        'tt' => [], 'code' => [], 'kbd' => [], 'samp' => [],
        'del' => [], 'ins' => [],
        'cite'       => [],
        'q'          => [],
        'video'      => ['src', 'poster', 'controls', 'width', 'height'],
        // 'iframe'  => volontairement absent
    ];

    private static $AllowedSchemes = ['http', 'https', 'mailto'];

    private static $PresentationHTMLClasses = [
        'div' => ['title', 'author', 'lyrics', 'chorus', 'footer', 'song', 'songchorus', 'songcomment'],
        'p' => ['songtitle', 'songsubtitle'],
        'table' => ['songline'],
        'figure' => ['table'],
        'tr' => ['songlyricchord', 'songlyricline'],
        'span' => ['originaltitle', 'copyright', 'update', 'sources', 'key', 'songcommentsimple', 'songcommentbox'],
    ];

    private static $RichTextStyleProperties = [
        'color',
        'background-color',
        'border-color',
        'width',
        'height',
        'font-family',
        'font-size',
        'font-style',
        'font-weight',
        'text-align',
        'text-decoration',
    ];

    /**
     * Remplace l'ancien FilterHTML basé sur strip_tags().
     * Filtre les tags ET les attributs, valide les schémas d'URI.
     */
    public static function FilterHTML($sInput)
    {
        $sInput = trim($sInput);
        if ($sInput === '') {
            return '';
        }

        return self::sanitizeHtml($sInput);
    }

    public static function FilterPresentationHTML($sInput)
    {
        $sInput = trim($sInput);
        if ($sInput === '') {
            return '';
        }

        return self::sanitizeHtml($sInput, true, true);
    }

    public static function FilterRichTextHTML($sInput)
    {
        $sInput = trim($sInput);
        if ($sInput === '') {
            return '';
        }

        return self::sanitizeHtml($sInput, true);
    }

    private static function sanitizeHtml(string $html, bool $allowRichTextFormatting = false, bool $allowPresentationClasses = false): string
    {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML(
            '<?xml encoding="UTF-8"><div id="__root__">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();

        $root = $dom->getElementById('__root__');
        if ($root === null) {
            return '';
        }

        self::cleanNode($root, $dom, $allowRichTextFormatting, $allowPresentationClasses);

        $result = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $result .= $dom->saveHTML($child);
        }

        return $result;
    }

    private static function cleanNode(\DOMNode $node, \DOMDocument $dom, bool $allowRichTextFormatting = false, bool $allowPresentationClasses = false): void
    {
        $children = iterator_to_array($node->childNodes);

        foreach ($children as $child) {

            if ($child instanceof \DOMComment) {
                $node->removeChild($child);
                continue;
            }

            if ($child instanceof \DOMText) {
                continue;
            }

            if (!$child instanceof \DOMElement) {
                $node->removeChild($child);
                continue;
            }

            $tagName = strtolower($child->tagName);

            if ($allowRichTextFormatting && $tagName === 'figure' && self::cleanYouTubeMedia($child, $dom)) {
                continue;
            }

            if (!array_key_exists($tagName, self::$AllowedHTMLTags)
                && !($allowRichTextFormatting && in_array($tagName, ['strong', 'em', 'figure'], true))) {
                // Balise interdite : on nettoie récursivement puis on "déroule"
                // (on garde le contenu texte/enfants, comportement proche de strip_tags)
                self::cleanNode($child, $dom, $allowRichTextFormatting, $allowPresentationClasses);

                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }

            // Balise autorisée : filtrage des attributs
            $allowedAttrs = self::$AllowedHTMLTags[$tagName] ?? [];
            $richTextStyleTags = ['div', 'p', 'span', 'figure', 'table', 'col', 'td', 'th', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
            if ($allowRichTextFormatting && in_array($tagName, $richTextStyleTags, true)) {
                $allowedAttrs[] = 'style';
            }
            $allowFigureTableClass = $allowRichTextFormatting && $tagName === 'figure';
            if (($allowPresentationClasses || $allowFigureTableClass)
                && array_key_exists($tagName, self::$PresentationHTMLClasses)) {
                $allowedAttrs[] = 'class';
            }
            $attributesToRemove = [];

            foreach (iterator_to_array($child->attributes) as $attr) {
                $attrName = strtolower($attr->name);

                if (!in_array($attrName, $allowedAttrs, true)) {
                    $attributesToRemove[] = $attr->name;
                    continue;
                }

                if (in_array($attrName, ['colspan', 'rowspan'], true)) {
                    if (!self::isSafeTableSpanAttribute($attrName, $attr->value)) {
                        $attributesToRemove[] = $attr->name;
                    }
                } elseif (in_array($attrName, ['width', 'height'], true)) {
                    if (!self::isSafeDimensionAttribute($attr->value)) {
                        $attributesToRemove[] = $attr->name;
                    }
                } elseif (in_array($attrName, ['href', 'src', 'poster'], true)) {
                    if (!self::isSafeUri($attr->value)) {
                        $attributesToRemove[] = $attr->name;
                    }
                } elseif (($allowPresentationClasses || $allowFigureTableClass) && $attrName === 'class') {
                    $classes = self::filterPresentationClasses($tagName, $attr->value);
                    if ($classes === '') {
                        $attributesToRemove[] = $attr->name;
                    } else {
                        $child->setAttribute($attr->name, $classes);
                    }
                } elseif ($allowRichTextFormatting && $attrName === 'style') {
                    $styles = self::filterRichTextStyles($attr->value);
                    if ($styles === '') {
                        $attributesToRemove[] = $attr->name;
                    } else {
                        $child->setAttribute($attr->name, $styles);
                    }
                }
            }

            foreach ($attributesToRemove as $attrName) {
                $child->removeAttribute($attrName);
            }

            self::cleanNode($child, $dom, $allowRichTextFormatting, $allowPresentationClasses);
        }
    }

    private static function cleanYouTubeMedia(\DOMElement $figure, \DOMDocument $dom): bool
    {
        $classes = preg_split('/\s+/', trim($figure->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY);
        if (!in_array('media', $classes ?: [], true)) {
            return false;
        }

        foreach ($figure->childNodes as $child) {
            if (!$child instanceof \DOMElement || strtolower($child->tagName) !== 'div' || !$child->hasAttribute('data-oembed-url')) {
                continue;
            }

            $url = trim($child->getAttribute('data-oembed-url'));
            if (!preg_match('~^https?://~i', $url)) {
                $url = 'https://' . $url;
            }
            $parts = parse_url($url);
            if (!$parts || !isset($parts['scheme'], $parts['host']) ||
                !in_array(strtolower($parts['scheme']), ['http', 'https'], true) ||
                isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
                continue;
            }
            $host = strtolower($parts['host']);
            if (strpos($host, 'www.') === 0) {
                $host = substr($host, 4);
            }
            $rawUrl = $host . ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
            $patterns = [
                '~^(?:m\.)?youtube\.com/watch\?v=([\w-]+)(?:&t=(\d+))?~',
                '~^(?:m\.)?youtube\.com/shorts/([\w-]+)(?:\?t=(\d+))?~',
                '~^(?:m\.)?youtube\.com/v/([\w-]+)(?:\?t=(\d+))?~',
                '~^youtube\.com/embed/([\w-]+)(?:\?start=(\d+))?~',
                '~^youtu\.be/([\w-]+)(?:\?t=(\d+))?~',
            ];
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $rawUrl, $match) !== 1) {
                    continue;
                }

                $id = $match[1];
                $start = $match[2] ?? '';
                $cleanFigure = $dom->createElement('figure');
                $cleanFigure->setAttribute('class', 'media');
                $wrapper = $dom->createElement('div');
                $wrapper->setAttribute('data-oembed-url', 'https://www.youtube.com/watch?v=' . $id . ($start !== '' ? '&t=' . $start : ''));
                $container = $dom->createElement('div');
                $container->setAttribute('style', 'position:relative;padding-bottom:56.25%;height:0;overflow:hidden;');
                $iframe = $dom->createElement('iframe');
                $iframe->setAttribute('src', 'https://www.youtube-nocookie.com/embed/' . $id . ($start !== '' ? '?start=' . $start : ''));
                $iframe->setAttribute('style', 'position:absolute;top:0;left:0;width:100%;height:100%;');
                $iframe->setAttribute('frameborder', '0');
                $iframe->setAttribute('allow', 'autoplay; encrypted-media');
                $iframe->setAttribute('allowfullscreen', '');
                $container->appendChild($iframe);
                $wrapper->appendChild($container);
                $cleanFigure->appendChild($wrapper);
                $figure->parentNode->replaceChild($cleanFigure, $figure);
                return true;
            }
        }

        return false;
    }

    private static function filterPresentationClasses(string $tagName, string $classes): string
    {
        $allowedClasses = self::$PresentationHTMLClasses[$tagName] ?? [];
        $classList = preg_split('/\s+/', trim($classes), -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_values(array_intersect($classList ?: [], $allowedClasses)));
    }

    private static function filterRichTextStyles(string $styles): string
    {
        $safeStyles = [];

        foreach (explode(';', $styles) as $declaration) {
            $separator = strpos($declaration, ':');
            if ($separator === false) {
                continue;
            }

            $property = strtolower(trim(substr($declaration, 0, $separator)));
            $value = trim(substr($declaration, $separator + 1));
            if (!in_array($property, self::$RichTextStyleProperties, true) || !self::isSafePresentationStyleValue($property, $value)) {
                continue;
            }

            $safeStyles[$property] = $property . ': ' . $value;
        }

        return implode('; ', array_values($safeStyles));
    }

    private static function isSafePresentationStyleValue(string $property, string $value): bool
    {
        if ($value === '' || preg_match('/[<>{}\\\\]|url\s*\(|expression\s*\(|@import|javascript/i', $value)) {
            return false;
        }

        switch ($property) {
            case 'color':
            case 'background-color':
            case 'border-color':
                return preg_match('/^(#[0-9a-f]{3,4}|#[0-9a-f]{6}|#[0-9a-f]{8}|[a-z]{1,24}|(?:rgb|rgba|hsl|hsla)\(\s*[-+.\d,%\s\/]+\))$/i', $value) === 1;
            case 'font-family':
                return preg_match('/^[\p{L}\p{N}\s,"\x27-]{1,120}$/u', $value) === 1;
            case 'font-size':
                return preg_match('/^(?:xx-small|x-small|small|medium|large|x-large|xx-large|smaller|larger|\d+(?:\.\d+)?(?:px|pt|em|rem|%))$/i', $value) === 1;
            case 'width':
            case 'height':
                return in_array(strtolower($value), ['auto', 'min-content', 'max-content', 'fit-content'], true)
                    || preg_match('/^(?:0|(?:\d+(?:\.\d+)?|\.\d+)(?:px|pt|pc|in|cm|mm|em|rem|ex|ch|vw|vh|vmin|vmax|%))$/i', $value) === 1;
            case 'font-style':
                return in_array(strtolower($value), ['normal', 'italic', 'oblique'], true);
            case 'font-weight':
                return in_array(strtolower($value), ['normal', 'bold', 'bolder', 'lighter', '100', '200', '300', '400', '500', '600', '700', '800', '900'], true);
            case 'text-align':
                return in_array(strtolower($value), ['left', 'center', 'right', 'justify', 'start', 'end'], true);
            case 'text-decoration':
                return preg_match('/^(?:none|underline|overline|line-through)(?:\s+(?:underline|overline|line-through))*$/i', $value) === 1;
            default:
                return false;
        }
    }

    private static function isSafeDimensionAttribute(string $value): bool
    {
        return preg_match('/^(?:\d+(?:\.\d+)?|\.\d+)(?:px|pt|pc|in|cm|mm|em|rem|ex|ch|vw|vh|vmin|vmax|%)?$/i', trim($value)) === 1;
    }

    private static function isSafeTableSpanAttribute(string $attribute, string $value): bool
    {
        if (!ctype_digit($value)) {
            return false;
        }

        $span = (int)$value;
        return $span <= 1000 && ($attribute === 'rowspan' || $span > 0);
    }

    private static function isSafeUri(string $uri): bool
    {
        $uri = trim($uri);

        if (!preg_match('#^([a-zA-Z][a-zA-Z0-9+.\-]*):#', $uri, $matches)) {
            return true; // relative, pas de schéma => ok
        }

        return in_array(strtolower($matches[1]), self::$AllowedSchemes, true);
    }

    // Processes and Validates custom field data based on its type.
    //
    // Returns false if the data is not valid, true otherwise.
    //
    public static function validateCustomField($type, &$data, $col_Name, &$aErrors)
    {
        $aLocaleInfo = Bootstrapper::getRealLocalInfo();

        $bErrorFlag = false;
        $aErrors[$col_Name] = '';

        switch ($type) {
            // Validate a date field
            case 2:
                // this part will work with each date format
                // Philippe logel
                $data = InputUtils::FilterDate($data);

                if (strlen($data) > 0) {
                    $dateString = InputUtils::parseAndValidateDate($data);
                    if ($dateString === false) {
                        $aErrors[$col_Name] = _('Not a valid date');
                        $bErrorFlag = true;
                    } else {
                        $data = $dateString;
                    }
                }
                break;

            // Handler for 4-digit year
            case 6:
                if (strlen($data) != 0) {
                    if (!is_numeric($data) || strlen($data) != 4) {
                        $aErrors[$col_Name] = _('Invalid Year');
                        $bErrorFlag = true;
                    } elseif ($data > 2155 || $data < 1901) {
                        $aErrors[$col_Name] = _('Out of range: Allowable values are 1901 to 2155');
                        $bErrorFlag = true;
                    }
                }
                break;

            // Handler for integer numbers
            case 8:
                if (strlen($data) != 0) {
                    if ($aLocaleInfo['thousands_sep']) {
                        $data = preg_replace('/' . $aLocaleInfo['thousands_sep'] . '/i', '', $data);  // remove any thousands separators
                    }
                    if (!is_numeric($data)) {
                        $aErrors[$col_Name] = _('Invalid Number');
                        $bErrorFlag = true;
                    } elseif ($data < -2147483648 || $data > 2147483647) {
                        $aErrors[$col_Name] = _('Number too large. Must be between -2147483648 and 2147483647');
                        $bErrorFlag = true;
                    }
                }
                break;

            // Handler for money amounts
            case 10:
                if (strlen($data) != 0) {
                    if ($aLocaleInfo['mon_thousands_sep']) {
                        $data = preg_replace('/' . $aLocaleInfo['mon_thousands_sep'] . '/i', '', $data);
                    }
                    if (!is_numeric($data)) {
                        $aErrors[$col_Name] = _('Invalid Number');
                        $bErrorFlag = true;
                    } elseif ($data > 999999999.99) {
                        $aErrors[$col_Name] = _('Money amount too large. Maximum is $999999999.99');
                        $bErrorFlag = true;
                    }
                }
                break;

            // Otherwise ignore.. some types do not need validation or filtering
            default:
                break;
        }

        return !$bErrorFlag;
    }

    public static function LegacyFilterInputArr($arr, $key, $type = 'string', $size = 1)
    {
        if (array_key_exists($key, $arr)) {
            return InputUtils::LegacyFilterInput($arr[$key], $type, $size);
        } else {
            return InputUtils::LegacyFilterInput('', $type, $size);
        }
    }

    public static function assembleYearMonthDay($sYear, $sMonth, $sDay, $pasfut = 'future')
    {
        // This function takes a year, month and day from parseAndValidateDate.  On success this
        // function returns a string in the form "YYYY-MM-DD".  It returns FALSE on failure.
        // The year can be either 2 digit or 4 digit.  If a 2 digit year is passed the $passfut
        // indicates whether to return a 4 digit year in the past or the future.  The parameter
        // $passfut is not needed for the current year.  If unspecified it assumes the two digit year
        // is either this year or one of the next 99 years.

        // Parse the year
        // Take a 2 or 4 digit year and return a 4 digit year.  Use $pasfut to determine if
        // two digit year maps to past or future 4 digit year.
        if (strlen($sYear) == 2) {
            $thisYear = date('Y');
            $twoDigit = mb_substr($thisYear, 2, 2);
            if ($sYear == $twoDigit) {
                // Assume 2 digit year is this year
                $sYear = mb_substr($thisYear, 0, 4);
            } elseif ($pasfut == 'future') {
                // Assume 2 digit year is in next 99 years
                if ($sYear > $twoDigit) {
                    $sYear = mb_substr($thisYear, 0, 2) . $sYear;
                } else {
                    $sNextCentury = $thisYear + 100;
                    $sYear = mb_substr($sNextCentury, 0, 2) . $sYear;
                }
            } else {
                // Assume 2 digit year was is last 99 years
                if ($sYear < $twoDigit) {
                    $sYear = mb_substr($thisYear, 0, 2) . $sYear;
                } else {
                    $sLastCentury = $thisYear - 100;
                    $sYear = mb_substr($sLastCentury, 0, 2) . $sYear;
                }
            }
        } elseif (strlen($sYear) == 4) {
            $sYear = $sYear;
        } else {
            return false;
        }

        // Parse the Month
        // Take a one or two character month and return a two character month
        if (strlen($sMonth) == 1) {
            $sMonth = '0' . $sMonth;
        } elseif (strlen($sMonth) == 2) {
            $sMonth = $sMonth;
        } else {
            return false;
        }

        // Parse the Day
        // Take a one or two character day and return a two character day
        if (strlen($sDay) == 1) {
            $sDay = '0' . $sDay;
        } elseif (strlen($sDay) == 2) {
            $sDay = $sDay;
        } else {
            return false;
        }

        $sScanString = $sYear . '-' . $sMonth . '-' . $sDay;
        list($iYear, $iMonth, $iDay) = sscanf($sScanString, '%04d-%02d-%02d');

        if (checkdate($iMonth, $iDay, $iYear)) {
            return $sScanString;
        } else {
            return false;
        }
    }

    public static function parseAndValidateDate($data, $locale = 'US', $pasfut = 'future')
    {
        // This function was written because I had no luck finding a PHP
        // function that would reliably parse a human entered date string for
        // dates before 1/1/1970 or after 1/19/2038 on any Operating System.
        //
        // This function has hooks for US English M/D/Y format as well as D/M/Y.  The
        // default is M/D/Y for date.  To change to D/M/Y use anything but "US" for
        // $locale.
        //
        // Y-M-D is allowed if the delimiter is "-" instead of "/"
        //
        // In order to help this function guess a two digit year a "past" or "future" flag is
        // passed to this function.  If no flag is passed the function assumes that two digit
        // years are in the future (or the current year).
        //
        // Month and day may be either 1 character or two characters (leading zeroes are not
        // necessary)

        // Determine if the delimiter is "-" or "/".  The delimiter must appear
        // twice or a FALSE will be returned.

        if (mb_substr_count($data, '-') == 2) {
            // Assume format is Y-M-D
            $iFirstDelimiter = strpos($data, '-');
            $iSecondDelimiter = strpos($data, '-', $iFirstDelimiter + 1);

            // Parse the year.
            $sYear = mb_substr($data, 0, $iFirstDelimiter);

            // Parse the month
            $sMonth = mb_substr($data, $iFirstDelimiter + 1, $iSecondDelimiter - $iFirstDelimiter - 1);

            // Parse the day
            $sDay = mb_substr($data, $iSecondDelimiter + 1);

            // Put into YYYY-MM-DD form
            return InputUtils::assembleYearMonthDay($sYear, $sMonth, $sDay, $pasfut);
        } elseif ((mb_substr_count($data, '/') == 2) && ($locale == 'US')) {
            // Assume format is M/D/Y
            $iFirstDelimiter = strpos($data, '/');
            $iSecondDelimiter = strpos($data, '/', $iFirstDelimiter + 1);

            // Parse the month
            $sMonth = mb_substr($data, 0, $iFirstDelimiter);

            // Parse the day
            $sDay = mb_substr($data, $iFirstDelimiter + 1, $iSecondDelimiter - $iFirstDelimiter - 1);

            // Parse the year
            $sYear = mb_substr($data, $iSecondDelimiter + 1);

            // Put into YYYY-MM-DD form
            return InputUtils::assembleYearMonthDay($sYear, $sMonth, $sDay, $pasfut);
        } elseif (mb_substr_count($data, '/') == 2) {
            // Assume format is D/M/Y
            $iFirstDelimiter = strpos($data, '/');
            $iSecondDelimiter = strpos($data, '/', $iFirstDelimiter + 1);

            // Parse the day
            $sDay = mb_substr($data, 0, $iFirstDelimiter);

            // Parse the month
            $sMonth = mb_substr($data, $iFirstDelimiter + 1, $iSecondDelimiter - $iFirstDelimiter - 1);

            // Parse the year
            $sYear = mb_substr($data, $iSecondDelimiter + 1);

            // Put into YYYY-MM-DD form
            return InputUtils::assembleYearMonthDay($sYear, $sMonth, $sDay, $pasfut);
        }

        // If we made it this far it means the above logic was unable to parse the date.
        // Now try to parse using the function strtotime().  The strtotime() function does
        // not gracefully handle dates outside the range 1/1/1970 to 1/19/2038.  For this
        // reason consider strtotime() as a function of last resort.
        $timeStamp = strtotime($data);
        if ($timeStamp == false || $timeStamp <= 0) {
            // Some Operating Sytems and older versions of PHP do not gracefully handle
            // negative timestamps.  Bail if the timestamp is negative.
            return false;
        }

        // Now use the date() function to convert timestamp into YYYY-MM-DD
        $dateString = date('Y-m-d', $timeStamp);

        if (strlen($dateString) != 10) {
            // Common sense says we have a 10 charater string.  If not, something is wrong
            // and it's time to bail.
            return false;
        }

        if ($dateString > '1970-01-01' && $dateString < '2038-01-19') {
            // Success!
            return $dateString;
        }

        // Should not have made it this far.  Something is wrong so bail.
        return false;
    }

    public static function translate_special_charset($string, $sCSVExportCharset = "UTF-8")
    {
        if (empty($string))
            return "";

        return ($sCSVExportCharset == "UTF-8") ? gettext($string) : iconv('UTF-8', $sCSVExportCharset, gettext($string));
    }

    public static function FilterString($sInput)
    {
        $sInput = strip_tags(trim($sInput));        
        return $sInput;
    }    

    public static function FilterStringNonUTF8($sInput)
    {
        $sInput = preg_replace('/[\x00-\x1F\x80-\xFF]/', '', $sInput);

        return $sInput;
    }   

    public static function FilterChar($sInput, $size = 1)
    {
        $clean = self::sanitizeHtml(trim($sInput));
        return mb_substr($clean, 0, $size);
    }

    public static function FilterInt($sInput)
    {
        return (int) intval(trim($sInput));
    }

    public static function FilterFloat($sInput)
    {
        $sInput = str_replace(",", ".", $sInput);

        return (float) floatval(trim($sInput));
    }

    public static function FilterDate($sInput)
    {
        // Attempts to take a date in any format and convert it to YYYY-MM-DD format
        // Logel Philippe
        if (empty($sInput))
            return "1900-01-01";
        else {
            $date = DateTime::createFromFormat(SystemConfig::getValue('sDatePickerFormat'), $sInput);
            if ($date != false) {
                return $date->format('Y-m-d');
            } else {
                return null;
            }
        }
    }

    // Sanitizes user input as a security measure
    // Optionally, a filtering type and size may be specified.  By default, strip any tags from a string.
    // Note that a database connection must already be established for the mysqli_real_escape_string function to work.
    public static function LegacyFilterInput($sInput, $type = 'string', $size = 1)
    {
        global $cnInfoCentral;
        if (strlen($sInput) > 0) {
            switch ($type) {
                case 'string':
                    return mysqli_real_escape_string($cnInfoCentral, self::FilterString($sInput));
                case 'htmltext':
                    return mysqli_real_escape_string($cnInfoCentral, self::FilterHTML($sInput));
                case 'char':
                    return mysqli_real_escape_string($cnInfoCentral, self::FilterChar($sInput, $size));
                case 'int':
                    return self::FilterInt($sInput);
                case 'float':
                    return self::FilterFloat($sInput);
                case 'date':
                    return self::FilterDate($sInput);
            }
        } else {
            return '';
        }
    }
}
