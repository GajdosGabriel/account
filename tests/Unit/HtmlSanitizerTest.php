<?php

namespace Tests\Unit;

use App\Services\Mailing\HtmlSanitizer;
use PHPUnit\Framework\TestCase;

class HtmlSanitizerTest extends TestCase
{
    public function test_keeps_colors_alignment_and_size_from_editor(): void
    {
        $html = '<p style="text-align: center"><span style="color: rgb(220, 38, 38); background-color: #fef08a; font-size: 18px">Akcia</span></p>';

        $this->assertSame(
            '<p style="text-align: center"><span style="color: rgb(220, 38, 38); background-color: #fef08a; font-size: 18px">Akcia</span></p>',
            HtmlSanitizer::sanitize($html)
        );
    }

    public function test_drops_dangerous_styles_and_attributes(): void
    {
        $html = '<span style="background-image: url(https://x.test/a.png); color: red; background-color: url(x); position: fixed" onclick="x()">Text</span><img src="x">';

        $this->assertSame('<span style="color: red">Text</span>', HtmlSanitizer::sanitize($html));
    }

    public function test_lines_from_div_stay_on_own_lines(): void
    {
        $this->assertSame(
            'Ďakujem.<br>S pozdravom<br>Gabriel Gajdoš',
            HtmlSanitizer::sanitize('Ďakujem.<br>S pozdravom<div>Gabriel Gajdoš</div>')
        );
        $this->assertSame(
            'Riadok<br>Druhý<br><br>Po prázdnom',
            HtmlSanitizer::sanitize('Riadok<div>Druhý</div><div><br></div><div>Po prázdnom</div>')
        );
        $this->assertSame('<p>Odsek</p>Ďalej', HtmlSanitizer::sanitize('<p>Odsek</p><div>Ďalej</div>'));
    }

    public function test_removes_style_with_nothing_allowed(): void
    {
        $this->assertSame('<p>Text</p>', HtmlSanitizer::sanitize('<p style="position: absolute; behavior: expression(alert(1))">Text</p>'));
    }

    public function test_removes_script_and_style_tags_with_content(): void
    {
        $html = '<p>Ahoj</p><script>alert(1)</script><style>body{display:none}</style><p>Svet</p>';

        $this->assertSame('<p>Ahoj</p><p>Svet</p>', HtmlSanitizer::sanitize($html));
    }

    public function test_drops_protocol_relative_and_javascript_hrefs(): void
    {
        $html = '<a href="//evil.test/phish">A</a><a href="/\evil.test">B</a><a href="javascript:alert(1)">C</a><a href="/lokalna">D</a><a href="https://ok.test">E</a>';

        $this->assertSame(
            '<a rel="noopener nofollow" target="_blank">A</a>'
            .'<a rel="noopener nofollow" target="_blank">B</a>'
            .'<a rel="noopener nofollow" target="_blank">C</a>'
            .'<a href="/lokalna" rel="noopener nofollow" target="_blank">D</a>'
            .'<a href="https://ok.test" rel="noopener nofollow" target="_blank">E</a>',
            HtmlSanitizer::sanitize($html)
        );
    }
}
