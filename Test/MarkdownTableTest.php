<?php

namespace Kanboard\Plugin\Reckoner\Test;

use DOMDocument;
use DOMXPath;
use Kanboard\Plugin\Reckoner\Model\MarkdownTable;
use KanboardTests\units\Base;

class MarkdownTableTest extends Base
{
    public function testBothColumnsAreLiteralWhenKanboardRendersTheTable(): void
    {
        $expression = '**x** | <b>y</b> [a](javascript:z)';
        $result = '<script>x</script> &lt;b&gt;';
        $punctuation = 'Literal ` \\ | ~~ #1 https://example.test';
        $markdown = MarkdownTable::render([
            ['expression' => $expression, 'kind' => 'error', 'error' => $result, 'text' => ''],
            ['expression' => "one\r\ntwo\nthree\rfour", 'kind' => 'number', 'error' => '', 'text' => '12'],
            ['expression' => $punctuation, 'kind' => 'error', 'error' => 'a ` b', 'text' => ''],
        ]);
        $this->assertStringContainsString('\*\*x\*\* \| &lt;b&gt;y&lt;/b&gt; \[a\]\(javascript:z\)', $markdown);
        $html = $this->container['helper']->text->markdown($markdown);
        $document = new DOMDocument();
        $document->loadHTML($html);
        $xpath = new DOMXPath($document);
        $this->assertSame(0, $xpath->query('//b | //strong | //a | //script | //code | //del')->length);
        $cells = $xpath->query('//td');
        $this->assertSame(6, $cells->length);
        $this->assertSame($expression, $cells->item(0)->textContent);
        $this->assertSame($result, $cells->item(1)->textContent);
        $this->assertSame('one two three four', $cells->item(2)->textContent);
        $this->assertSame($punctuation, $cells->item(4)->textContent);
        $this->assertSame('a ` b', $cells->item(5)->textContent);
    }
}
