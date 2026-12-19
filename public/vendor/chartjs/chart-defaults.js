// Default font semua chart: sama dengan teks halaman (Inter), ukuran minimal 11px.
(function () {
    if (!window.Chart) return;
    // Simpan Chart.js CDN (yang dipasangi plugin annotation). resources/js/app.js nanti
    // menimpa window.Chart dengan build Vite tanpa plugin annotation.
    window.CdnChart = window.Chart;
    var d = window.Chart.defaults;
    d.font.family = "Inter, ui-sans-serif, system-ui, sans-serif";
    d.font.size = 11;
    d.color = '#4b5563'; // gray-600
})();
