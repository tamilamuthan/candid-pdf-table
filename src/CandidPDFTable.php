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

class CandidPDFTable {
    // row entry: ['cells' => [CandidPDFCell,...], 'type' => 'header'|'row'|'item'|'total']
    private $rows = [];
    private $columns; // number of data columns (excludes serial)
    private $colWidths = []; // per-data-column percent (optional)
    private $autoWidths = []; // computed in render()
    private $tableWidth = 180.0; // mm default
    private $leftMargin = null;
    private $topMargin  = null;

    // serial column settings
    private $serialEnabled = false;
    private $serialCaption = "S.NO";
    private $serialWidthPercent = 8.0;

    public function __construct(int $dataColumns = 1) {
        $this->columns = max(1, $dataColumns);
    }

    /* ---------------- Layout API ---------------- */
    public function showSerialNumber(string $caption = "S.NO", ?float $widthPercent = null) {
        $this->serialEnabled = true;
        $this->serialCaption = $caption;
        if ($widthPercent !== null) $this->serialWidthPercent = max(0.0, (float)$widthPercent);
        return $this;
    }
    public function setSerialWidth(float $percent) { $this->serialWidthPercent = max(0.0, $percent); return $this; }
    public function setColumnWidth(int $dataIndex, float $percent) { 
        if ($dataIndex < 0 || $dataIndex >= $this->columns) throw new \InvalidArgumentException("dataIndex out of range");
        $this->colWidths[$dataIndex] = max(0.0, (float)$percent); 
        return $this; 
    }
    public function setWidth(float $mm) { $this->tableWidth = max(1.0, $mm); return $this; }
    public function setMargin(float $left, float $top) { $this->leftMargin = $left; $this->topMargin = $top; return $this; }

    /* ---------------- Row creation ---------------- */
    public function getCell(string $text = "", int $colspan = 1,
    string $align = "L",
    string $style = ""): CandidPDFCell {
        return new CandidPDFCell($text, $colspan, $align, $style);
    }

    // header: ensure serial header cell is inserted immediately if serial enabled
    public function addHeaderRow(array $cells) {
        $normalized = $this->normalizeCells($cells);
        if ($this->serialEnabled) {
            $firstText = isset($normalized[0]) ? trim((string)$normalized[0]->text) : '';
            if ($firstText !== $this->serialCaption) array_unshift($normalized, $this->getCell($this->serialCaption, 1, "C"));
        }
        $this->validateColspans($normalized);
        $this->rows[] = ['cells'=>$normalized, 'type'=>'header'];
        return $this;
    }

    public function addRow(array $cells) {
        $normalized = $this->normalizeCells($cells);
        $this->validateColspans($normalized);
        $this->rows[] = ['cells'=>$normalized, 'type'=>'row'];
        return $this;
    }

    // item: insert serial placeholder now so other methods can address visual col 0 reliably
    public function addItem(array $cells) {
        $normalized = $this->normalizeCells($cells);
        if ($this->serialEnabled) array_unshift($normalized, new CandidPDFCell("", 1, "C"));
        $this->validateColspans($normalized);
        $this->rows[] = ['cells'=>$normalized, 'type'=>'item'];
        return $this;
    }

    public function addTotalRow(string $label, float $amount) {
        $hasSerial = $this->serialEnabled ? 1 : 0;
        $dataCols = $this->columns;
        $cells = [];
        if ($hasSerial) $cells[] = $this->getCell("");
        if ($dataCols < 2) {
            $cells[] = $this->getCell("<b>$label</b>")->setAlign("R");
            $cells[] = $this->getCell("<b>".number_format($amount,2)."</b>")->setAlign("R");
        } else {
            $span = $dataCols - 2;
            if ($span > 0) $cells[] = $this->getCell("")->setColspan($span);
            $cells[] = $this->getCell("<b>$label</b>")->setAlign("R");
            $cells[] = $this->getCell("<b>".number_format($amount,2)."</b>")->setAlign("R");
        }
        $this->validateColspans($cells);
        $this->rows[] = ['cells'=>$cells, 'type'=>'total'];
        return $this;
    }

    // addLine: insert an empty row with serial placeholder + data columns cells
    public function addEmptyRow(int $visibleRowNum = 0, string $position = 'bottom') {
        $cells = [];
        if ($this->serialEnabled) $cells[] = $this->getCell("");
        for ($d = 0; $d < $this->columns; $d++) $cells[] = $this->getCell("");
        $entry = ['cells'=>$cells, 'type'=>'row'];
        if ($visibleRowNum <= 0) { $this->rows[] = $entry; return $this; }
        $abs = $this->getAbsoluteIndexForVisibleRow($visibleRowNum);
        if ($abs === null) { $this->rows[] = $entry; return $this; }
        $pos = strtolower($position) === 'top' ? $abs : $abs + 1;
        array_splice($this->rows, $pos, 0, [$entry]);
        return $this;
    }

    /* -------------- Cell access: getCellAt -------------- */
    /**
     * getCellAt(visibleRowNum, dataColIndex)
     * - visibleRowNum is 1-based row index (simple array mapping: row1 => index 0)
     * - dataColIndex is 0-based for data columns; pass -1 to target serial column
     * If cell exists, returns it. If not, creates a new single-col cell, inserts at correct position and returns it.
     */
    public function getCellAt(int $visibleRowNum, $dataColIndex): CandidPDFCell {
        $abs = $this->getAbsoluteIndexForVisibleRow($visibleRowNum);
        if ($abs === null) throw new \InvalidArgumentException("No row at visible index $visibleRowNum");
        $vis = $this->mapDataToVisualCol($dataColIndex);

        // Try to find existing cell covering vis
        $cell = $this->getCellReference($abs, $vis);
        if ($cell !== null) return $cell;

        // Create and insert a new CandidPDFCell at the correct position
        $new = $this->getCell("");
        $cells = &$this->rows[$abs]['cells'];

        $cursor = 0;
        $insertPos = 0;
        foreach ($cells as $idx => $c) {
            if ($cursor >= $vis) { $insertPos = $idx; break; }
            $cursor += $c->colspan;
            $insertPos = $idx + 1;
        }
        array_splice($cells, $insertPos, 0, [$new]);
        return $new;
    }

    public function setPos(float $left, float $top) {
        $this->leftMargin = $left;
        $this->topMargin = $top;
        return $this;
    }

    public function centerHorizontal($pdf) {
        $pageWidth = $pdf->getPageWidth();      // total width including margins
        $tableWidth = $this->tableWidth;        // you already store table width in mm

        // TCPDF default units match your tableWidth (mm)
        $left = ($pageWidth - $tableWidth) / 2;

        // Do not let it go negative
        if ($left < 0) $left = 0;

        $this->leftMargin = $left;
        return $this;
    }

    public function addOuterBorder()
    {
        $leftCol = $this->serialEnabled ? -1 : 0;

        $this->setColumnLines($leftCol, 'left', 1);
        $this->setColumnLines($this->columns - 1, 'right', 1);
        $this->setRowLines(1, 'top', 1);
        $this->setRowLines($this->getLastTableRow(), 'bottom', 1);

        return $this;
    }

    public function addInnerBorder(): self
    {
        $lastRow = $this->getLastTableRow();
        if ($lastRow === null) return $this;

        $startCol = $this->serialEnabled ? -1 : 0;
        $endCol   = $this->columns - 1;

        for ($c = $startCol; $c < $endCol; $c++) {
            $this->setColumnLines($c, 'right', 1);
        }


        for ($r = 1; $r < $lastRow; $r++) {
            $this->setRowLines($r, 'bottom', 1);
        }

        return $this;
    }

    public function addTableBorder(): self
    {
        $lastRow = $this->getLastTableRow();
        if ($lastRow === null) return $this;

        for ($c = 0; $c < $this->columns - 1; $c++) {
            $this->setColumnLines($c, 'right', 1);
        }

        $leftCol = $this->serialEnabled ? -1 : 0;
        $this->setColumnLines($leftCol, 'left', 1);
        $this->setColumnLines($this->columns - 1, 'right', 1);

        for ($r = 1; $r < $lastRow; $r++) {
            $this->setRowLines($r, 'bottom', 1);
        }

        $this->setRowLines(1, 'top', 1);
        $this->setRowLines($lastRow, 'bottom', 1);

        return $this;
    }




    public function getLeft()  { return $this->leftMargin; }
    public function getTop()   { return $this->topMargin; }

    /* -------------- Line control API (per-cell, per-row, per-column) -------------- */
    // per-cell
    public function showLine(int $visibleRowNum, $dataColIndex, string $side) {
        return $this->setCellLineValue($visibleRowNum, $dataColIndex, $side, 1);
    }
    public function hideLine(int $visibleRowNum, $dataColIndex, string $side) {
        return $this->setCellLineValue($visibleRowNum, $dataColIndex, $side, 0);
    }
    public function toggleLine(int $visibleRowNum, $dataColIndex, string $side) {
        $abs = $this->getAbsoluteIndexForVisibleRow($visibleRowNum);
        if ($abs === null) throw new \InvalidArgumentException("No row at visible index $visibleRowNum");
        $vis = $this->mapDataToVisualCol($dataColIndex);
        $cell = $this->getCellReference($abs, $vis);
        if ($cell === null) {
            // create and toggle on
            $cell = $this->getCellAt($visibleRowNum, $dataColIndex);
            return $this->setCellLineValue($visibleRowNum, $dataColIndex, $side, 1);
        }
        $side = strtolower($side);
        if ($side === 'left') $cell->left = $cell->left ? 0 : 1;
        elseif ($side === 'right') $cell->right = $cell->right ? 0 : 1;
        elseif ($side === 'top') $cell->top = $cell->top ? 0 : 1;
        elseif ($side === 'bottom') $cell->bottom = $cell->bottom ? 0 : 1;
        elseif ($side === 'horizontal') { $cell->top = $cell->top ? 0 : 1; $cell->bottom = $cell->bottom ? 0 : 1; }
        elseif ($side === 'vertical') { $cell->left = $cell->left ? 0 : 1; $cell->right = $cell->right ? 0 : 1; }
        elseif ($side === 'both' || $side === 'all') {
            $cell->left = $cell->left ? 0 : 1; $cell->right = $cell->right ? 0 : 1;
            $cell->top = $cell->top ? 0 : 1; $cell->bottom = $cell->bottom ? 0 : 1;
        }
        return $this;
    }

    // set all sides for one entire row (walks visual cells present in that row)
    public function setRowLines(int $visibleRowNum, string $side, int $value) {
        $abs = $this->getAbsoluteIndexForVisibleRow($visibleRowNum);
        if ($abs === null) throw new \InvalidArgumentException("No row at visible index $visibleRowNum");
        $v = $value ? 1 : 0;
        foreach ($this->rows[$abs]['cells'] as $cell) {
            $cell->setSide($side, $v);
        }
        return $this;
    }

    // set column lines across all rows: map data->visual and set THAT visual index for every row
    public function setColumnLines(int $dataColIndex, string $side, int $value) {
        $visIndex = $this->mapDataToVisualCol($dataColIndex);
        $v = $value ? 1 : 0;
        foreach ($this->rows as $i => &$r) {
            $cell = $this->getCellReference($i, $visIndex);
            if ($cell !== null) $cell->setSide($side, $v);
            else {
                // if missing, insert placeholder cell so column op is explicit
                $this->getCellAt($i+1, $dataColIndex)->setSide($side, $v);
            }
        }
        return $this;
    }

    public function clearAllLines() {
        foreach ($this->rows as $i => &$r) {
            foreach ($r['cells'] as $c) {
                $c->left = $c->right = $c->top = $c->bottom = 0;
            }
        }
        return $this;
    }

    /* -------------- Helpers & internals -------------- */
    private function setCellLineValue(int $visibleRowNum, $dataColIndex, string $side, int $value) {
        $abs = $this->getAbsoluteIndexForVisibleRow($visibleRowNum);
        if ($abs === null) throw new \InvalidArgumentException("No row at visible index $visibleRowNum");
        $vis = $this->mapDataToVisualCol($dataColIndex);
        $cell = $this->getCellReference($abs, $vis);
        if ($cell === null) {
            // create cell then set
            $cell = $this->getCellAt($visibleRowNum, $dataColIndex);
        }
        $cell->setSide($side, $value ? 1 : 0);
        return $this;
    }

    // visibleRowNum -> absolute index (1-based to 0-based direct mapping)
    private function getAbsoluteIndexForVisibleRow(int $visibleRowNum) {
        $idx = $visibleRowNum - 1;
        return isset($this->rows[$idx]) ? $idx : null;
    }

    // map data column (-1 for serial) to visual column index (serial shifts by +1)
    private function mapDataToVisualCol($dataColIndex): int {
        if ($dataColIndex === -1 || $dataColIndex === 'serial' || $dataColIndex === 's') {
            if (!$this->serialEnabled) throw new \InvalidArgumentException("Serial column not enabled");
            return 0;
        }
        $dataIdx = (int)$dataColIndex;
        if ($dataIdx < 0 || $dataIdx >= $this->columns) throw new \InvalidArgumentException("dataColIndex out of range");
        $offset = $this->serialEnabled ? 1 : 0;
        return $dataIdx + $offset;
    }

    // returns the cell that covers visual column visColIndex (respecting colspans)
    private function getCellReference(int $absRowIndex, int $visColIndex): ?CandidPDFCell {
        if (!isset($this->rows[$absRowIndex])) return null;
        $cells = &$this->rows[$absRowIndex]['cells'];
        $v = 0;
        foreach ($cells as $c) {
            if ($v === $visColIndex) return $c;
            $v += $c->colspan;
            if ($v > $visColIndex) return $c;
        }
        return null;
    }

    private function normalizeCells(array $cells) : array {
        $normalized = [];
        foreach ($cells as $c) {
            if ($c instanceof CandidPDFCell) $normalized[] = $c;
            else $normalized[] = $this->getCell((string)$c);
        }
        return $normalized;
    }

    // only validates each cell's colspan >= 1 (no global sum check)
    private function validateColspans(array $cells) {
        foreach ($cells as $c) {
            if (!($c instanceof CandidPDFCell)) throw new \InvalidArgumentException("All cells must be CandidPDFCell");
            if ($c->colspan < 1) throw new \InvalidArgumentException("Invalid colspan value");
        }
    }

    /* ---------------- Width computation & render ---------------- */
    // computeWidths is called inside render() with authoritative totalVisualCols
    private function computeWidths(int $totalVisualCols) {
        $serialPercent = $this->serialEnabled ? max(0.0, (float)$this->serialWidthPercent) : 0.0;
        $available = max(0.0, 100.0 - $serialPercent);
        $offset = $this->serialEnabled ? 1 : 0;

        $fixed = [];
        if ($this->serialEnabled) $fixed[0] = $serialPercent;
        for ($d = 0; $d < $this->columns; $d++) {
            $vis = $d + $offset;
            $fixed[$vis] = $this->colWidths[$d] ?? null;
        }

        $sumFixed = 0.0; $countUn = 0;
        for ($i = 0; $i < $totalVisualCols; $i++) {
            if ($i === 0 && $this->serialEnabled) continue;
            if (isset($fixed[$i]) && $fixed[$i] !== null) $sumFixed += $fixed[$i];
            else $countUn++;
        }
        $remaining = max(0.0, $available - $sumFixed);
        $per = $countUn ? ($remaining / $countUn) : 0.0;

        $this->autoWidths = [];
        for ($i = 0; $i < $totalVisualCols; $i++) {
            if ($i === 0 && $this->serialEnabled) $this->autoWidths[$i] = round($serialPercent, 6);
            else $this->autoWidths[$i] = isset($fixed[$i]) && $fixed[$i] !== null ? round($fixed[$i], 6) : round($per, 6);
        }

        // adjust rounding diff
        $sum = array_sum($this->autoWidths);
        $diff = 100.0 - $sum;
        if (abs($diff) > 1e-6) $this->autoWidths[$totalVisualCols - 1] = round($this->autoWidths[$totalVisualCols - 1] + $diff, 6);
    }

    /**
     * Returns the visible row number (1-based) of the last ITEM row.
     * If no item rows exist, returns null.
     */
    public function getLastItemRow(): ?int
    {
        $last = null;

        foreach ($this->rows as $i => $r) {
            if ($r['type'] === 'item') {
                $last = $i + 1;   // convert array index → visible row num
            }
        }

        return $last;
    }

    /**
     * Returns the visible row number (1-based) of the final table row.
     * If no rows exist, returns null.
     */
    public function getLastTableRow(): ?int
    {
        $count = count($this->rows);
        return $count > 0 ? $count : null;
    }

    /* ------------------ Additional helper methods ------------------ */

    /**
     * Returns the visible row number (1-based) of the first ITEM row.
     * If no item rows exist, returns null.
     */
    public function getFirstItemRow(): ?int
    {
        foreach ($this->rows as $i => $r) {
            if (isset($r['type']) && $r['type'] === 'item') return $i + 1;
        }
        return null;
    }

    /**
     * Returns an array of visible row numbers (1-based) for all ITEM rows.
     * Example return: [2,4,5]
     */
    public function getItemRows(): array
    {
        $out = [];
        foreach ($this->rows as $i => $r) {
            if (isset($r['type']) && $r['type'] === 'item') $out[] = $i + 1;
        }
        return $out;
    }

    /**
     * Returns the row type string for the given visible row (1-based).
     * Possible values: 'header','row','item','total'. Throws if row not present.
     */
    public function getRowType(int $visibleRowNum): string
    {
        $abs = $this->getAbsoluteIndexForVisibleRow($visibleRowNum);
        if ($abs === null) throw new \InvalidArgumentException("No row at visible index {$visibleRowNum}");
        return $this->rows[$abs]['type'] ?? 'row';
    }

    /**
     * Returns the number of cell objects in the given visible row.
     * This counts the cell objects (not the visual columns). To get the visual column span sum, use getRowVisualColspan().
     */
    public function getCellCount(int $visibleRowNum): int
    {
        $abs = $this->getAbsoluteIndexForVisibleRow($visibleRowNum);
        if ($abs === null) throw new \InvalidArgumentException("No row at visible index {$visibleRowNum}");
        return count($this->rows[$abs]['cells']);
    }

    /**
     * Returns the total visual column colspan sum for the row (i.e. sum of each cell->colspan).
     * This is the number of visual columns that row covers.
     */
    public function getRowVisualColspan(int $visibleRowNum): int
    {
        $abs = $this->getAbsoluteIndexForVisibleRow($visibleRowNum);
        if ($abs === null) throw new \InvalidArgumentException("No row at visible index {$visibleRowNum}");
        $sum = 0;
        foreach ($this->rows[$abs]['cells'] as $c) $sum += (int) $c->colspan;
        return $sum;
    }

    /**
     * Remove the row at the given visible row number (1-based).
     * Returns $this for chaining.
     */
    public function removeRow(int $visibleRowNum)
    {
        $abs = $this->getAbsoluteIndexForVisibleRow($visibleRowNum);
        if ($abs === null) throw new \InvalidArgumentException("No row at visible index {$visibleRowNum}");
        array_splice($this->rows, $abs, 1);
        return $this;
    }

    /**
     * Insert a new row at the given visible row position.
     *
     * @param int $visibleRowNum 1-based target row. If 0, appends to the end.
     * @param array $cells array of CandidPDFCell or strings for the new row content
     * @param string $position 'before' or 'after' relative to visibleRowNum (default 'after')
     * @param string $type optional row type: 'row'|'item'|'header'|'total' (default 'row')
     *
     * Returns $this for chaining.
     */
    public function insertRow(int $visibleRowNum, array $cells, string $position = 'after', string $type = 'row')
    {
        // normalize
        $normalized = $this->normalizeCells($cells);

        // If serialEnabled and inserting an 'item' row, ensure serial placeholder exists at start
        if ($this->serialEnabled && $type === 'item') {
            // If caller already provided serial cell at start it's fine; otherwise add placeholder
            $firstText = isset($normalized[0]) ? trim((string)$normalized[0]->text) : '';
            if ($firstText !== $this->serialCaption) array_unshift($normalized, new CandidPDFCell("", 1, "C"));
        } elseif ($this->serialEnabled && $type === 'header') {
            // if header and serial, ensure header caption in first cell
            $firstText = isset($normalized[0]) ? trim((string)$normalized[0]->text) : '';
            if ($firstText !== $this->serialCaption) array_unshift($normalized, $this->getCell($this->serialCaption,1)->setAlign("C"));
        }

        $this->validateColspans($normalized);

        $entry = ['cells' => $normalized, 'type' => $type];

        // append if visibleRowNum<=0 or table empty
        if ($visibleRowNum <= 0 || count($this->rows) === 0) {
            $this->rows[] = $entry;
            return $this;
        }

        $abs = $this->getAbsoluteIndexForVisibleRow($visibleRowNum);
        if ($abs === null) {
            // if requested position not found, append
            $this->rows[] = $entry;
            return $this;
        }

        $pos = strtolower($position) === 'before' ? $abs : $abs + 1;
        array_splice($this->rows, $pos, 0, [$entry]);
        return $this;
    }

    /* ---------------- End of helpers ---------------- */


    /**
     * Render: compute total visual columns now and only now, compute widths,
     * ensure serial placeholders exist, then output HTML using only cell flags.
     */
    public function render($pdf) {
        $totalVisualCols = $this->columns + ($this->serialEnabled ? 1 : 0);

        // compute widths
        $this->computeWidths($totalVisualCols);

        // ensure serial placeholders exist for rows missing it
        if ($this->serialEnabled) {
            foreach ($this->rows as $i => &$r) {
                $cells = $r['cells'];
                $sum = 0; foreach ($cells as $c) $sum += $c->colspan;
                if ($sum < $totalVisualCols) {
                    // place serial placeholder at beginning if missing
                    array_unshift($cells, new CandidPDFCell(($r['type'] === 'header' ? $this->serialCaption : ""), 1, "C"));
                    $r['cells'] = $cells;
                }
            }
            unset($r);
        }

        // position
        if ($this->leftMargin !== null && $this->topMargin !== null) $pdf->SetXY($this->leftMargin, $this->topMargin);

        // Always emit per-cell inline borders (table border attribute set to 0)
        $tableStyle = 'border-collapse: collapse;';
        $html = '<table border="0" cellpadding="4" style="width:'.$this->tableWidth.'mm; '.$tableStyle.'">';

        $serialCounter = 1;
        foreach ($this->rows as $absIndex => $r) {
            $cells = $r['cells'];
            $type = $r['type'];
            $isItem = ($type === 'item');

            $html .= "<tr>";
            $vis = 0;
            foreach ($cells as $cell) {
                $widthSum = 0.0;
                for ($k = 0; $k < $cell->colspan; $k++) $widthSum += ($this->autoWidths[$vis + $k] ?? 0.0);

                // serial numbering
                $cellText = $cell->text;
                if ($this->serialEnabled && $vis === 0 && $isItem && trim((string)$cellText) === "") {
                    $cell->text = $serialCounter++;
                }

                $style = $cell->getBorderStyleString();
                $html .= '<td colspan="'.$cell->colspan.'" width="'.$widthSum.'%" align="'.$cell->align.'" style="'.htmlspecialchars($style).'">' . $cell->text . '</td>';

                $vis += $cell->colspan;
            }

            // if missing visual cols (shouldn't happen after placeholder insertion), append filler
            $sumSpan = 0; foreach ($cells as $c) $sumSpan += $c->colspan;
            if ($sumSpan < $totalVisualCols) {
                $missing = $totalVisualCols - $sumSpan;
                $filler = new CandidPDFCell("", $missing);
                $fStyle = $filler->getBorderStyleString();
                $html .= '<td colspan="'.$missing.'" style="'.htmlspecialchars($fStyle).'"></td>';
            }

            $html .= "</tr>";
        }

        $html .= "</table>";
        $pdf->writeHTML($html, true, false, false, false, '');
        return $this;
    }
}