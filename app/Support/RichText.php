<?php

namespace App\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Allow-list sanitizer for every piece of staff-written HTML that ends up in a
 * public page, an email or a PDF (opening descriptions, message templates,
 * document templates). {{merge_fields}} and [[field:key]] are plain text, so
 * they pass through untouched.
 */
class RichText
{
    public static function clean(string $html): string
    {
        $config = (new HtmlSanitizerConfig)
            ->allowElement('p')
            ->allowElement('br')
            ->allowElement('strong')
            ->allowElement('em')
            ->allowElement('u')
            ->allowElement('s')
            ->allowElement('a', ['href'])
            ->allowElement('ul')
            ->allowElement('ol')
            ->allowElement('li')
            ->allowElement('h2')
            ->allowElement('h3')
            ->allowElement('h4')
            ->allowElement('blockquote')
            ->allowElement('span')
            ->allowElement('table')
            ->allowElement('thead')
            ->allowElement('tbody')
            ->allowElement('tr')
            ->allowElement('td')
            ->allowElement('th')
            ->dropElement('script')
            ->dropElement('style')
            ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
            // `<a href="{{portal_link}}">` is a relative URL until it is merged.
            ->allowRelativeLinks();

        return (new HtmlSanitizer($config))->sanitize($html);
    }
}
