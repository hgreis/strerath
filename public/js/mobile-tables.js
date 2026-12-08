/*
 * Tabellen auf schmalen Bildschirmen lesbar machen (CSS dazu: app.css, Abschnitt "Mobil").
 *
 * - Listen-Tabellen (eine Kopfzeile nur aus <th>, Datenzeilen mit class="my1001")
 *   werden zu Karten: jede Zelle bekommt den Spaltenkopf als data-label.
 * - Alle anderen Tabellen kommen in einen Container, den man seitlich wischen kann.
 *
 * Steuerung je Tabelle:  class="table-cards"  => immer Karten
 *                        data-mobile="scroll" => nie Karten, nur wischen
 *                        data-mobile="off"    => gar nichts ändern
 */
(function () {
    'use strict';

    function isHeaderRow(row) {
        return row.cells.length > 0 && Array.prototype.every.call(row.cells, function (c) {
            return c.tagName === 'TH';
        });
    }

    function cardHeader(table) {
        var rows = Array.prototype.slice.call(table.rows);
        var headers = rows.filter(isHeaderRow);
        var hasDataRows = rows.some(function (r) { return r.classList.contains('my1001'); });

        if (table.dataset.mobile === 'scroll') return null;
        if (!table.classList.contains('table-cards') && !hasDataRows) return null;
        if (headers.length !== 1) return null; // keine oder verschachtelte Kopfzeilen
        var head = headers[0];
        var nested = Array.prototype.some.call(head.cells, function (c) { return c.rowSpan > 1; });
        return nested ? null : head;
    }

    function makeCards(table, head) {
        // je Spalte: Beschriftung, und ob sie die Fortsetzung eines Kopfes mit colspan ist
        var labels = [];
        Array.prototype.forEach.call(head.cells, function (c) {
            var text = c.textContent.replace(/\s+/g, ' ').trim();
            if (text === '#') text = '';
            for (var i = 0; i < c.colSpan; i++) {
                labels.push({ text: i === 0 ? text : '', cont: i > 0 && text !== '' });
            }
        });

        table.classList.add('table-cards');
        head.classList.add('tc-head');

        Array.prototype.forEach.call(table.rows, function (row) {
            if (row === head || isHeaderRow(row)) return;
            var col = 0;
            Array.prototype.forEach.call(row.cells, function (cell) {
                var label = labels[col] || { text: '', cont: false };
                if (!cell.hasAttribute('data-label') && label.text) {
                    cell.setAttribute('data-label', label.text);
                } else if (label.cont) {
                    cell.classList.add('tc-cont'); // weitere Zelle unter demselben Spaltenkopf
                }
                if (!cell.textContent.trim() && !cell.querySelector('*') && !cell.classList.contains('tc-open')) {
                    cell.classList.add('tc-empty');
                }
                col += cell.colSpan;
            });
        });
    }

    function makeScrollable(table) {
        if (table.parentElement && table.parentElement.classList.contains('table-scroll')) return;
        // Tabellen in Tabellen nicht einzeln einpacken, die äußere scrollt bereits
        if (table.parentElement && table.parentElement.closest('table')) return;
        // Beträge/Zahlen nicht mitten in der Zahl umbrechen
        Array.prototype.forEach.call(table.querySelectorAll('td, th'), function (cell) {
            if (/^[-+]?[\d.,\s]*\d[\d.,\s]*(€|%)?$/.test(cell.textContent.trim())) {
                cell.classList.add('tc-num');
            }
        });
        var wrap = document.createElement('div');
        wrap.className = 'table-scroll';
        table.parentNode.insertBefore(wrap, table);
        wrap.appendChild(table);
    }

    function enhance() {
        var tables = document.querySelectorAll('.container table');
        // Sehr viele Tabellen (z.B. eine pro Tour): ohne Layout-Abfragen arbeiten, das bleibt schnell
        Array.prototype.forEach.call(tables, function (table) {
            if (table.dataset.mobile === 'off') return;
            var head = cardHeader(table);
            if (head) {
                makeCards(table, head);
            } else {
                makeScrollable(table);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', enhance);
    } else {
        enhance();
    }
})();
