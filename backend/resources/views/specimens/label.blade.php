<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Specimen label</title>
    <style>
        @page { margin: 4mm; }
        body { margin: 0; font-family: Arial, sans-serif; color: #000; }
        .label { width: 70mm; min-height: 35mm; border: 1px solid #000; box-sizing: border-box; padding: 3mm; }
        .barcode { display: block; width: 64mm; height: 15mm; }
        .value { margin-top: 2mm; font-size: 11px; font-weight: 700; text-align: center; word-break: break-all; }
        .accession { margin-top: 1mm; font-size: 12px; text-align: center; }
        .specimen-type { margin-top: 1mm; font-size: 10px; text-transform: uppercase; text-align: center; }
        @media print { .label { border: 0; } }
    </style>
</head>
<body>
    <div class="label">
        <svg class="barcode" data-code="{{ $barcode_identifier }}" role="img" aria-label="Barcode {{ $barcode_identifier }}"></svg>
        <div class="value">{{ $barcode_identifier }}</div>
        <div class="accession">{{ $accession_number }}</div>
        <div class="specimen-type">{{ $specimen_type }}</div>
    </div>
    <script>
        (function () {
            var patterns = [
                '212222','222122','222221','121223','121322','131222','122213','122312','132212','221213',
                '221312','231212','112232','122132','122231','113222','123122','123221','223211','221132',
                '221231','213212','223112','312131','311222','321122','321221','312212','322112','322211',
                '212123','212321','232121','111323','131123','131321','112313','132113','132311','211313',
                '231113','231311','112133','112331','132131','113123','113321','133121','313121','211331',
                '231131','213113','213311','213131','311123','311321','331121','312113','312311','332111',
                '314111','221411','431111','111224','111422','121124','121421','141122','141221','112214',
                '112412','122114','122411','142112','142211','241211','221114','413111','241112','134111',
                '111242','121142','121241','114212','124112','124211','411212','421112','421211','212141',
                '214121','412121','111143','111341','131141','114113','114311','411113','411311','113141',
                '114131','311141','411131','211412','211214','211232','2331112'
            ];
            var svg = document.querySelector('.barcode');
            var code = svg.getAttribute('data-code');
            var values = [104];
            for (var i = 0; i < code.length; i++) values.push(code.charCodeAt(i) - 32);
            var checksum = values[0];
            for (var p = 1; p < values.length; p++) checksum += values[p] * p;
            values.push(checksum % 103);
            values.push(106);
            var units = '';
            values.forEach(function (value) { units += patterns[value]; });
            var width = 0;
            for (var u = 0; u < units.length; u++) width += parseInt(units.charAt(u), 10);
            var quiet = 2;
            var scale = (64 * 3.7795) / (width + quiet * 2);
            svg.setAttribute('viewBox', '0 0 ' + (width + quiet * 2) * scale + ' 150');
            var x = quiet * scale;
            var html = '';
            var drawBlack = true;
            for (var n = 0; n < units.length; n++) {
                var unitWidth = parseInt(units.charAt(n), 10) * scale;
                if (drawBlack) html += '<rect x="' + x + '" y="0" width="' + unitWidth + '" height="150"/>';
                x += unitWidth;
                drawBlack = !drawBlack;
            }
            svg.innerHTML = html;
            window.setTimeout(function () { window.print(); }, 100);
        }());
    </script>
</body>
</html>
