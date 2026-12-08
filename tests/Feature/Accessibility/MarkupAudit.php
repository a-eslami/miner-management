<?php

namespace Tests\Feature\Accessibility;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;

/**
 * Static accessibility checks on a rendered page (NFR-6; design TS6 "NFR-6, accessibility", TD11).
 *
 * Every check returns a list of problems, each naming the element ("<a href="#x">: no accessible
 * name"), so a failing test shows every defect of every page in one run. The checks only read the
 * markup: they cannot judge contrast, focus visibility, reflow or the keyboard order a browser
 * builds, which stay manual (see AccessibleMarkupTest).
 */
final class MarkupAudit
{
    /** Input types that are not filled in by the user and need no label. */
    private const UNLABELLED_INPUT_TYPES = ['hidden', 'submit', 'reset', 'button', 'image'];

    /** Classes that take an element out of view (Tailwind). */
    private const HIDING_CLASSES = ['sr-only', 'hidden', 'invisible'];

    /** Elements that can take keyboard focus without a tabindex. */
    private const FOCUSABLE = 'a[href], button, input:not([type="hidden"]), select, textarea, summary, [tabindex]';

    /** Elements and roles that need an accessible name. */
    private const NAMED_CONTROLS = 'a[href], button, summary, [role="button"], [role="link"]';

    /** Attributes whose value is a list of IDs in the same document. */
    private const ID_REFERENCE_ATTRIBUTES = ['aria-labelledby', 'aria-describedby', 'aria-controls', 'aria-owns', 'aria-errormessage'];

    public static function parse(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }

    /**
     * Page structure: lang="en", a non-empty title (with "Error: " only when the page shows
     * errors), one main landmark, a banner header, one non-empty h1, and with $requireNav a
     * navigation landmark. Every nav has its own accessible name when there is more than one.
     *
     * @return list<string>
     */
    public static function structureProblems(HTMLDocument $document, bool $requireNav, bool $showsErrors = false): array
    {
        $problems = [];

        if ($document->documentElement?->getAttribute('lang') !== 'en') {
            $problems[] = '<html>: lang is '.var_export($document->documentElement?->getAttribute('lang'), true).', not "en"';
        }

        $title = self::normalise($document->title);
        if ($title === '' || ! str_contains($title, 'Miner Manager') || self::normalise(str_replace(['Miner Manager', 'Error:', '-'], '', $title)) === '') {
            $problems[] = '<title>: "'.$title.'" does not name the page and the site';
        }
        if (str_starts_with($title, 'Error: ') !== $showsErrors) {
            $problems[] = '<title>: "'.$title.'" '.($showsErrors ? 'does not start' : 'starts').' with "Error: "';
        }

        $mains = $document->querySelectorAll('main, [role="main"]');
        if ($mains->length !== 1) {
            $problems[] = "<main>: {$mains->length} main landmarks, expected exactly 1";
        }

        $banners = array_filter(
            iterator_to_array($document->querySelectorAll('header')),
            static fn (Element $header): bool => $header->closest('main, article, aside, nav, section') === null,
        );
        if ($banners === []) {
            $problems[] = '<header>: no banner header outside main';
        }

        $navs = iterator_to_array($document->querySelectorAll('nav, [role="navigation"]'));
        if ($requireNav && array_filter($navs, static fn (Element $nav): bool => $nav->closest('main') === null) === []) {
            $problems[] = '<nav>: no navigation landmark outside main';
        }
        if (count($navs) > 1) {
            $names = array_map(self::accessibleName(...), $navs);
            if (in_array('', $names, true) || count(array_unique($names)) !== count($names)) {
                $problems[] = '<nav>: '.count($navs).' navigation landmarks without distinct names: '.json_encode($names);
            }
        }

        $headings = $document->querySelectorAll('h1');
        if ($headings->length !== 1 || self::normalise((string) $headings->item(0)?->textContent) === '') {
            $problems[] = "<h1>: {$headings->length} h1 elements, expected exactly 1 with text";
        }

        return $problems;
    }

    /**
     * The first focusable element is a link to the main content: its fragment names an element
     * that exists and is the main landmark or inside it.
     *
     * @return list<string>
     */
    public static function skipLinkProblems(HTMLDocument $document): array
    {
        $first = self::focusable($document)[0] ?? null;

        if ($first === null) {
            return ['no focusable element at all'];
        }

        $href = (string) $first->getAttribute('href');
        if ($first->localName !== 'a' || ! str_starts_with($href, '#') || strlen($href) < 2) {
            return ['first focusable element '.self::describe($first).' is not a skip link to the main content'];
        }

        $target = $document->getElementById(substr($href, 1));
        if ($target === null) {
            return ['skip link '.self::describe($first).': no element with id "'.substr($href, 1).'"'];
        }
        if ($target->closest('main, [role="main"]') === null) {
            return ['skip link '.self::describe($first).': target '.self::describe($target).' is not the main content'];
        }
        if (self::accessibleName($first) === '') {
            return ['skip link '.self::describe($first).': no text'];
        }

        return [];
    }

    /**
     * No positive tabindex (it breaks the visual focus order) and no tabindex that is not an integer.
     *
     * @return list<string>
     */
    public static function tabindexProblems(HTMLDocument $document): array
    {
        $problems = [];

        foreach ($document->querySelectorAll('[tabindex]') as $element) {
            $value = trim((string) $element->getAttribute('tabindex'));

            if (preg_match('/\A-?\d+\z/', $value) !== 1 || (int) $value > 0) {
                $problems[] = self::describe($element).': tabindex="'.$value.'"';
            }
        }

        return $problems;
    }

    /**
     * Every <img> has an alt attribute. A non-empty one names the image; alt="" is accepted only on
     * an image also hidden from assistive technology (aria-hidden="true" or role presentation/none).
     *
     * @return list<string>
     */
    public static function imageProblems(HTMLDocument $document): array
    {
        $problems = [];

        foreach ($document->querySelectorAll('img') as $image) {
            if (! $image->hasAttribute('alt')) {
                $problems[] = self::describe($image).': no alt attribute';

                continue;
            }

            $decorative = $image->getAttribute('aria-hidden') === 'true'
                || in_array($image->getAttribute('role'), ['presentation', 'none'], true);

            if (self::normalise((string) $image->getAttribute('alt')) === '' && ! $decorative) {
                $problems[] = self::describe($image).': empty alt on an image that is not marked decorative';
            }
        }

        return $problems;
    }

    /**
     * Every link, button and disclosure summary has an accessible name.
     *
     * @return list<string>
     */
    public static function controlNameProblems(HTMLDocument $document): array
    {
        $problems = [];

        foreach ($document->querySelectorAll(self::NAMED_CONTROLS) as $control) {
            if (self::accessibleName($control) === '') {
                $problems[] = self::describe($control).': no accessible name';
            }
        }

        return $problems;
    }

    /**
     * IDs are unique, every ID reference (label for, aria-labelledby, aria-describedby, ...) and
     * every in-page link resolves to an element.
     *
     * @return list<string>
     */
    public static function idProblems(HTMLDocument $document): array
    {
        $problems = [];
        $seen = [];

        foreach ($document->querySelectorAll('[id]') as $element) {
            $id = (string) $element->getAttribute('id');

            if ($id === '' || isset($seen[$id])) {
                $problems[] = self::describe($element).': '.($id === '' ? 'empty id' : 'duplicate id "'.$id.'"');
            }

            $seen[$id] = true;
        }

        foreach ($document->querySelectorAll('[for], ['.implode('], [', self::ID_REFERENCE_ATTRIBUTES).']') as $element) {
            foreach (array_merge(['for'], self::ID_REFERENCE_ATTRIBUTES) as $attribute) {
                foreach (self::tokens($element->getAttribute($attribute)) as $id) {
                    if ($document->getElementById($id) === null) {
                        $problems[] = self::describe($element).": {$attribute} names a missing id \"{$id}\"";
                    }
                }
            }
        }

        foreach ($document->querySelectorAll('a[href^="#"]') as $link) {
            $fragment = substr((string) $link->getAttribute('href'), 1);

            if ($fragment !== '' && $document->getElementById($fragment) === null) {
                $problems[] = self::describe($link).': in-page link to a missing id';
            }
        }

        return $problems;
    }

    /**
     * Every input, select and textarea a user fills in has an id and a <label for> that exists,
     * has visible text, and is not hidden itself (sr-only, hidden, aria-hidden, or inside such an
     * element).
     *
     * @return list<string>
     */
    public static function labelProblems(HTMLDocument $document): array
    {
        $problems = [];

        foreach (self::fields($document) as $field) {
            $id = (string) $field->getAttribute('id');

            if ($id === '') {
                $problems[] = self::describe($field).': no id, so no <label for> can point at it';

                continue;
            }

            $labels = array_filter(
                iterator_to_array($document->querySelectorAll('label[for]')),
                static fn (Element $label): bool => $label->getAttribute('for') === $id,
            );

            if ($labels === []) {
                $problems[] = self::describe($field).': no <label for="'.$id.'">';

                continue;
            }

            foreach ($labels as $label) {
                if (self::visibleText($label) === '') {
                    $problems[] = self::describe($field).': its label has no visible text';
                }

                // A closed <details> hides the label and its field alike until the user opens it.
                if (($hidden = self::hiddenBy($label, closedDetailsHide: false)) !== null) {
                    $problems[] = self::describe($field).': its label is hidden by '.$hidden;
                }
            }
        }

        return $problems;
    }

    /**
     * A page shown without validation errors marks no field invalid and has no error summary.
     *
     * @return list<string>
     */
    public static function cleanFormProblems(HTMLDocument $document): array
    {
        $problems = [];

        foreach ($document->querySelectorAll('[aria-invalid="true"], #error-summary, [id$="-error"]') as $element) {
            $problems[] = self::describe($element).': error markup on a page without errors';
        }

        return $problems;
    }

    /**
     * A page re-shown after a failed POST: the title starts with "Error: "; the error summary is
     * an alert that takes focus, is labelled, and links to each invalid field; each invalid field
     * has aria-invalid="true" and aria-describedby naming an element that holds the same message;
     * every field marked invalid is listed in the summary and can be reached (not in a closed
     * <details>).
     *
     * @return list<string>
     */
    public static function errorLinkageProblems(HTMLDocument $document): array
    {
        $problems = [];

        if (! str_starts_with(self::normalise($document->title), 'Error: ')) {
            $problems[] = '<title>: "'.self::normalise($document->title).'" does not start with "Error: "';
        }

        $summary = $document->getElementById('error-summary');
        if ($summary === null) {
            return [...$problems, '#error-summary: missing'];
        }

        if ($summary->getAttribute('role') !== 'alert') {
            $problems[] = '#error-summary: role is '.var_export($summary->getAttribute('role'), true).', not "alert"';
        }
        if ($summary->getAttribute('tabindex') !== '-1' || ! $summary->hasAttribute('autofocus')) {
            $problems[] = '#error-summary: does not take focus on load (tabindex="-1" and autofocus)';
        }
        if (self::accessibleName($summary) === '' || ! $summary->hasAttribute('aria-labelledby')) {
            $problems[] = '#error-summary: not labelled by its heading';
        }

        $linked = [];
        $links = $summary->querySelectorAll('a');
        if ($links->length === 0) {
            $problems[] = '#error-summary: no links to the invalid fields';
        }

        foreach ($links as $link) {
            $href = (string) $link->getAttribute('href');
            $message = self::normalise($link->textContent);
            $field = str_starts_with($href, '#') ? $document->getElementById(substr($href, 1)) : null;

            if ($message === '') {
                $problems[] = '#error-summary '.self::describe($link).': no message text';
            }

            if ($field === null || ! in_array($field->localName, ['input', 'select', 'textarea'], true)) {
                $problems[] = '#error-summary '.self::describe($link).': does not point at a form field';

                continue;
            }

            $linked[] = (string) $field->getAttribute('id');
            $where = self::describe($field);

            if ($field->getAttribute('aria-invalid') !== 'true') {
                $problems[] = "{$where}: listed in the error summary but not aria-invalid=\"true\"";
            }

            $descriptions = array_map(
                static fn (string $id): string => self::normalise((string) $document->getElementById($id)?->textContent),
                self::tokens($field->getAttribute('aria-describedby')),
            );

            if ($descriptions === []) {
                $problems[] = "{$where}: no aria-describedby";
            } elseif (array_filter($descriptions, static fn (string $text): bool => $message !== '' && str_contains($text, $message)) === []) {
                $problems[] = "{$where}: aria-describedby ".json_encode($descriptions).' does not hold the message "'.$message.'"';
            }

            if ($field->getAttribute('aria-describedby') !== null
                && ! in_array($field->getAttribute('id').'-error', self::tokens($field->getAttribute('aria-describedby')), true)) {
                $problems[] = "{$where}: aria-describedby does not name #".$field->getAttribute('id').'-error (TD11)';
            }

            if (($hidden = self::hiddenBy($field)) !== null) {
                $problems[] = "{$where}: the invalid field is hidden by {$hidden}";
            }
        }

        foreach ($document->querySelectorAll('[aria-invalid="true"]') as $invalid) {
            if (! in_array((string) $invalid->getAttribute('id'), $linked, true)) {
                $problems[] = self::describe($invalid).': marked invalid but not listed in the error summary';
            }
        }

        return $problems;
    }

    /**
     * The fields the summary links to, by id, in summary order.
     *
     * @return list<string>
     */
    public static function summaryTargets(HTMLDocument $document): array
    {
        $targets = [];

        foreach ($document->querySelectorAll('#error-summary a[href^="#"]') as $link) {
            $targets[] = substr((string) $link->getAttribute('href'), 1);
        }

        return $targets;
    }

    /**
     * Scrollable regions: role="region", focusable with tabindex="0" (so keyboard users can
     * scroll them), and aria-labelledby resolving to a non-empty caption of the table inside.
     *
     * @return list<string>
     */
    public static function scrollRegionProblems(HTMLDocument $document): array
    {
        $problems = [];

        foreach ($document->querySelectorAll('.table-scroll, [role="region"]') as $region) {
            $where = self::describe($region);

            if ($region->getAttribute('role') !== 'region') {
                $problems[] = "{$where}: role is not \"region\"";
            }
            if ($region->getAttribute('tabindex') !== '0') {
                $problems[] = "{$where}: tabindex is not \"0\"";
            }

            $ids = self::tokens($region->getAttribute('aria-labelledby'));
            $label = $ids === [] ? null : $document->getElementById($ids[0]);

            if (count($ids) !== 1 || $label === null) {
                $problems[] = "{$where}: aria-labelledby does not name one existing element";
            } elseif (self::normalise($label->textContent) === '') {
                $problems[] = "{$where}: its label is empty";
            } elseif ($label->localName !== 'caption' || $label->closest('.table-scroll, [role="region"]') !== $region) {
                $problems[] = "{$where}: labelled by ".self::describe($label).', not by the caption of its table';
            }
        }

        return $problems;
    }

    /**
     * The accessible name, simplified from the accessible name computation: aria-labelledby, then
     * aria-label, then the text content (aria-hidden and hidden subtrees left out, an image counted
     * by its alt), then title.
     */
    public static function accessibleName(Element $element): string
    {
        $ids = self::tokens($element->getAttribute('aria-labelledby'));
        if ($ids !== []) {
            $document = $element->ownerDocument;
            $parts = array_map(
                static fn (string $id): string => $document instanceof HTMLDocument ? self::normalise((string) $document->getElementById($id)?->textContent) : '',
                $ids,
            );

            return self::normalise(implode(' ', $parts));
        }

        foreach ([self::normalise((string) $element->getAttribute('aria-label')), self::text($element, false), self::normalise((string) $element->getAttribute('title'))] as $name) {
            if ($name !== '') {
                return $name;
            }
        }

        return '';
    }

    /** The text a sighted user sees: no aria-hidden, hidden or screen-reader-only parts. */
    public static function visibleText(Element $element): string
    {
        return self::text($element, true);
    }

    /**
     * Why the element is out of view: the first of it and its ancestors that is hidden, sr-only or
     * aria-hidden, or (with $closedDetailsHide) a closed <details> it sits in outside the <summary>;
     * null when none is.
     */
    public static function hiddenBy(Element $element, bool $closedDetailsHide = true): ?string
    {
        for ($node = $element; $node !== null; $node = $node->parentElement) {
            if ($node->hasAttribute('hidden') || $node->getAttribute('aria-hidden') === 'true') {
                return self::describe($node);
            }

            foreach (self::HIDING_CLASSES as $class) {
                if ($node->classList->contains($class)) {
                    return self::describe($node).' (class '.$class.')';
                }
            }

            if ($closedDetailsHide && $node !== $element && $node->localName === 'details' && ! $node->hasAttribute('open')
                && $element->closest('summary')?->parentElement !== $node) {
                return 'a closed '.self::describe($node);
            }
        }

        return null;
    }

    /** "<input#email name=email>", "<a href="#main">Skip to main content</a>" */
    public static function describe(Element $element): string
    {
        $out = '<'.$element->localName;

        foreach (['id', 'name', 'type', 'href', 'for', 'class'] as $attribute) {
            if ($element->hasAttribute($attribute)) {
                $out .= ' '.$attribute.'="'.mb_strimwidth((string) $element->getAttribute($attribute), 0, 40, '...').'"';
            }
        }

        $text = mb_strimwidth(self::normalise($element->textContent), 0, 40, '...');

        return $out.'>'.($text !== '' ? $text.'</'.$element->localName.'>' : '');
    }

    /**
     * The fields a user fills in: every select and textarea, and every input that is not hidden
     * or a button.
     *
     * @return list<Element>
     */
    public static function fields(HTMLDocument $document): array
    {
        return array_values(array_filter(
            iterator_to_array($document->querySelectorAll('input, select, textarea')),
            static fn (Element $field): bool => $field->localName !== 'input'
                || ! in_array(strtolower((string) ($field->getAttribute('type') ?? 'text')), self::UNLABELLED_INPUT_TYPES, true),
        ));
    }

    /** @return list<Element> the elements that can take keyboard focus, in document order */
    public static function focusable(HTMLDocument $document): array
    {
        return array_values(array_filter(
            iterator_to_array($document->querySelectorAll(self::FOCUSABLE)),
            static fn (Element $element): bool => $element->getAttribute('tabindex') !== '-1' && ! $element->hasAttribute('disabled'),
        ));
    }

    public static function normalise(?string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $text));
    }

    /** @return list<string> */
    private static function tokens(?string $value): array
    {
        return array_values(array_filter(preg_split('/\s+/', trim((string) $value)) ?: [], static fn (string $token): bool => $token !== ''));
    }

    private static function text(Node $node, bool $visibleOnly): string
    {
        return self::normalise(self::rawText($node, $visibleOnly));
    }

    private static function rawText(Node $node, bool $visibleOnly): string
    {
        $text = '';

        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $text .= $child->textContent;

                continue;
            }

            if (! $child instanceof Element
                || $child->hasAttribute('hidden')
                || $child->getAttribute('aria-hidden') === 'true'
                || ($visibleOnly && $child->classList->contains('sr-only'))) {
                continue;
            }

            $text .= $child->localName === 'img' ? ' '.$child->getAttribute('alt').' ' : self::rawText($child, $visibleOnly);
        }

        return $text;
    }
}
