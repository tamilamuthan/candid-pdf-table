<?php
/**
 * -----------------------------------------------------------------------------
 * CandidPDFTable
 * -----------------------------------------------------------------------------
 *
 * Deterministic, colspan-aware table builder for TCPDF.
 *
 * @package   hadleen/candid-pdf-table
 * @author    Tamil Amuthan <amuthan@hadleen.com>
 * @copyright Copyright (c) 2026 Hadleen
 * @license   MIT
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
 * THE SOFTWARE.
 * -----------------------------------------------------------------------------
 */

namespace Hadleen\TCPDF\Table;

class CandidPDFCell {
    public $text;
    public $colspan;
    public $align;
    public $style;

    // 0 or 1 only
    public $left = 0;
    public $right = 0;
    public $top = 0;
    public $bottom = 0;

    public function __construct(string $text = "", int $colspan = 1, string $align = "L", string $style = "") {
        $this->text = $text;
        $this->colspan = max(1, $colspan);
        $this->align = $align;
        $this->style = $style;
    }

    // fluent setters
    public function setText(string $t) { $this->text = $t; return $this; }
    public function setColspan(int $c) { $this->colspan = max(1, $c); return $this; }
    public function setAlign(string $a) { $this->align = $a; return $this; }
    public function setStyle(string $s) { $this->style = $s; return $this; }

    // deterministic setter for side: value must be 0 or 1
    public function setSide(string $side, int $value) {
        $v = $value ? 1 : 0;
        $side = strtolower($side);
        if ($side === 'left') $this->left = $v;
        elseif ($side === 'right') $this->right = $v;
        elseif ($side === 'top') $this->top = $v;
        elseif ($side === 'bottom') $this->bottom = $v;
        elseif ($side === 'horizontal') { $this->top = $v; $this->bottom = $v; }
        elseif ($side === 'vertical') { $this->left = $v; $this->right = $v; }
        elseif ($side === 'both' || $side === 'all') { $this->left = $v; $this->right = $v; $this->top = $v; $this->bottom = $v; }
        return $this;
    }

    // produce inline CSS from flags (always explicit — no fallback)
    public function getBorderStyleString(): string {
        $rules = [];
        $rules[] = $this->top ? 'border-top:1px solid #000' : 'border-top:none';
        $rules[] = $this->bottom ? 'border-bottom:1px solid #000' : 'border-bottom:none';
        $rules[] = $this->left ? 'border-left:1px solid #000' : 'border-left:none';
        $rules[] = $this->right ? 'border-right:1px solid #000' : 'border-right:none';
        $base = trim($this->style);
        if ($base !== '') return $base . '; ' . implode(';', $rules) . ';';
        return implode(';', $rules) . ';';
    }
    public function addLine(string $text): self
    {
        if ($this->text !== '') {
            $this->text .= '<br>';
        }
        $this->text .= $text;
        return $this;
    }

}