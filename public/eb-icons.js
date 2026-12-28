/* EinvaBill local geometric stroke SVG icon system.
 * Hydrates <i class="fas fa-..."> / <span class="fa-..."> elements into crisp
 * 24x24 inline SVG icons with zero external CDN requests and full offline support.
 */
(function (root) {
  'use strict';

  var MODIFIERS = {
    'fa-spin': 1,
    'fa-pulse': 1,
    'fa-fw': 1,
    'fa-xs': 1,
    'fa-sm': 1,
    'fa-lg': 1,
    'fa-2x': 1,
    'fa-3x': 1,
    'fa-4x': 1,
    'fa-solid': 1,
    'fa-regular': 1,
    'fa-brands': 1,
    'fa-light': 1,
    'fa-duotone': 1,
    'fa-thin': 1
  };

  var ICONS = {
    'adjust': '<circle class="ico-accent" cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="9"/><path d="M12 3a9 9 0 0 1 0 18Z" fill="currentColor" stroke="none"/>',
    'arrow-down': '<path d="M12 5v14m0 0-6-6m6 6 6-6"/>',
    'arrow-left': '<path d="M19 12H5m0 0 6-6m-6 6 6 6"/>',
    'arrow-right': '<path d="M5 12h14m0 0-6-6m6 6-6 6"/>',
    'arrow-trend-up': '<path d="M3.5 16.5 9.5 10.5l4 4 7-7"/><path d="M15.5 7.5h5v5"/>',
    'arrow-up': '<path d="M12 19V5m0 0-6 6m6-6 6 6"/>',
    'ban': '<circle cx="12" cy="12" r="9"/><path d="m5.8 5.8 12.4 12.4"/>',
    'bars': '<path d="M4 6.5h16M4 12h16M4 17.5h16"/>',
    'bell': '<path class="ico-accent" d="M18 9a6 6 0 0 0-12 0c0 5-2 6.5-2 6.5h16S18 14 18 9Z"/><path d="M18 9a6 6 0 0 0-12 0c0 5-2 6.5-2 6.5h16S18 14 18 9Z"/><path d="M10.2 19a2 2 0 0 0 3.6 0"/>',
    'binoculars': '<circle cx="7" cy="15.5" r="3.5"/><circle cx="17" cy="15.5" r="3.5"/><path d="M10.5 15.5h3M4.2 13.4 6.5 6.5a2 2 0 0 1 1.9-1.4H10v6M19.8 13.4 17.5 6.5a2 2 0 0 0-1.9-1.4H14v6M10 9.5h4"/>',
    'bolt': '<path class="ico-accent" d="M13 2.5 4.5 13H11l-1 8.5L19.5 11H13V2.5Z"/><path d="M13 2.5 4.5 13H11l-1 8.5L19.5 11H13V2.5Z"/>',
    'box': '<path class="ico-accent" d="M3.5 8 12 3.5 20.5 8v8L12 20.5 3.5 16V8Z"/><path d="M3.5 8 12 3.5 20.5 8v8L12 20.5 3.5 16V8Z"/><path d="m3.5 8 8.5 4.5L20.5 8M12 12.5v8"/>',
    'boxes': '<path d="M4 13.5 8 11l4 2.5v4.5L8 20.5 4 18v-4.5ZM12 13.5 16 11l4 2.5v4.5L16 20.5 12 18v-4.5ZM8 5.5 12 3l4 2.5V10l-4 2.5L8 10V5.5Z"/><path d="m8 5.5 4 2.5 4-2.5M12 8v4.5"/>',
    'building': '<rect class="ico-accent" x="4" y="3" width="16" height="18" rx="1.5"/><rect x="4" y="3" width="16" height="18" rx="1.5"/><path d="M9 21v-4h6v4M8.5 7.5h1.5M14 7.5h1.5M8.5 11.5h1.5M14 11.5h1.5"/>',
    'calendar': '<rect class="ico-accent" x="3.5" y="5" width="17" height="15.5" rx="2"/><rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 10h17M8 3v3.5M16 3v3.5"/>',
    'calendar-check': '<rect class="ico-accent" x="3.5" y="5" width="17" height="15.5" rx="2"/><rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 10h17M8 3v3.5M16 3v3.5m-6.8 9.2 2 2 4-4"/>',
    'calendar-times': '<rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 10h17M8 3v3.5M16 3v3.5M9.5 13.5l5 5m0-5-5 5"/>',
    'camera': '<path class="ico-accent" d="M3.5 8.5A2 2 0 0 1 5.5 6.5h2l1.5-2h6l1.5 2h2a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2v-9Z"/><path d="M3.5 8.5A2 2 0 0 1 5.5 6.5h2l1.5-2h6l1.5 2h2a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2v-9Z"/><circle cx="12" cy="12.5" r="3.2"/>',
    'chart-area': '<path class="ico-accent" d="M4 18.5V13l4.5-4 4 3.5L20 6v12.5H4Z"/><path d="M4 4.5v15h16"/><path d="m4 14 4.5-4.5 4 3.5L20 6.5"/>',
    'chart-bar': '<rect class="ico-accent" x="4" y="12" width="3.5" height="7.5" rx=".8"/><rect class="ico-accent" x="10.2" y="7" width="3.5" height="12.5" rx=".8"/><rect class="ico-accent" x="16.5" y="10" width="3.5" height="9.5" rx=".8"/><path d="M3.5 19.5h17"/><rect x="4" y="12" width="3.5" height="7.5" rx=".8"/><rect x="10.2" y="7" width="3.5" height="12.5" rx=".8"/><rect x="16.5" y="10" width="3.5" height="9.5" rx=".8"/>',
    'chart-line': '<path class="ico-accent" d="M4 18.5 9.2 12l3.8 3 6.5-8V19.5H4v-1Z"/><path d="M4 4.5v15h16"/><path d="m4 16 5.2-5 3.8 3 6.5-7"/>',
    'chart-pie': '<path class="ico-accent" d="M12 3a9 9 0 0 1 9 9h-9V3Z"/><circle cx="12" cy="12" r="9"/><path d="M12 3v9h9"/>',
    'check': '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
    'check-circle': '<circle class="ico-accent" cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.5 2.5 4.8-5"/>',
    'check-double': '<path d="m2.5 12.5 4 4L15 8m-4 8.5 1.8 1.8L21.5 9"/>',
    'chevron-down': '<path d="m6 9.5 6 6 6-6"/>',
    'chevron-left': '<path d="m14.5 6-6 6 6 6"/>',
    'chevron-right': '<path d="m9.5 6 6 6-6 6"/>',
    'chevron-up': '<path d="m6 14.5 6-6 6 6"/>',
    'circle': '<circle cx="12" cy="12" r="7" fill="currentColor" stroke="none"/>',
    'circle-notch': '<path d="M12 3.5a8.5 8.5 0 1 1-6.5 3"/>',
    'clipboard-list': '<rect class="ico-accent" x="5" y="4.5" width="14" height="16.5" rx="2"/><rect x="5" y="4.5" width="14" height="16.5" rx="2"/><rect x="9" y="2.5" width="6" height="3.5" rx="1"/><path d="M9 11h6M9 14.5h6M9 18h4"/>',
    'clock': '<circle class="ico-accent" cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="9"/><path d="M12 7.5V12l3.2 2"/>',
    'cog': '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.6.85 1 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1Z"/>',
    'coins': '<ellipse class="ico-accent" cx="9.5" cy="7.5" rx="5.5" ry="2.5"/><ellipse cx="9.5" cy="7.5" rx="5.5" ry="2.5"/><path d="M4 7.5v4c0 1.4 2.5 2.5 5.5 2.5s5.5-1.1 5.5-2.5v-4M4 11.5v4c0 1.4 2.5 2.5 5.5 2.5"/><ellipse cx="15" cy="14.5" rx="5" ry="2.2"/><path d="M10 14.5v3.5c0 1.2 2.2 2.2 5 2.2s5-1 5-2.2v-3.5"/>',
    'comment-dots': '<path class="ico-accent" d="M4 5.5A2.5 2.5 0 0 1 6.5 3h11A2.5 2.5 0 0 1 20 5.5v8a2.5 2.5 0 0 1-2.5 2.5H10l-4.5 4v-4A2.5 2.5 0 0 1 4 13.5v-8Z"/><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3h11A2.5 2.5 0 0 1 20 5.5v8a2.5 2.5 0 0 1-2.5 2.5H10l-4.5 4v-4A2.5 2.5 0 0 1 4 13.5v-8Z"/><circle cx="8.5" cy="9.5" r=".9" fill="currentColor" stroke="none"/><circle cx="12" cy="9.5" r=".9" fill="currentColor" stroke="none"/><circle cx="15.5" cy="9.5" r=".9" fill="currentColor" stroke="none"/>',
    'copy': '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15H4a1.5 1.5 0 0 1-1.5-1.5V4.5A1.5 1.5 0 0 1 4 3h9a1.5 1.5 0 0 1 1.5 1.5V6"/>',
    'credit-card': '<rect class="ico-accent" x="2.5" y="5.5" width="19" height="13" rx="2"/><rect x="2.5" y="5.5" width="19" height="13" rx="2"/><path d="M2.5 10h19M6.5 14.5h4"/>',
    'crosshairs': '<circle cx="12" cy="12" r="7.5"/><path d="M12 2.5v3M12 18.5v3M2.5 12h3M18.5 12h3"/><circle cx="12" cy="12" r="1.5" fill="currentColor" stroke="none"/>',
    'crown': '<path class="ico-accent" d="M3.5 18.5 2.5 7l5 4.5L12 5l4.5 6.5 5-4.5-1 11.5h-17Z"/><path d="M3.5 18.5 2.5 7l5 4.5L12 5l4.5 6.5 5-4.5-1 11.5h-17Z"/>',
    'database': '<ellipse class="ico-accent" cx="12" cy="6" rx="7.5" ry="3"/><ellipse cx="12" cy="6" rx="7.5" ry="3"/><path d="M4.5 6v6c0 1.7 3.4 3 7.5 3s7.5-1.3 7.5-3V6M4.5 12v6c0 1.7 3.4 3 7.5 3s7.5-1.3 7.5-3v-6"/>',
    'download': '<path d="M12 4v11m0 0-4.2-4.2M12 15l4.2-4.2"/><path d="M4.5 19.5h15"/>',
    'edit': '<path d="M12 20h8.5"/><path d="M16.5 3.8a2.1 2.1 0 0 1 3 3L8 18.3l-4 1 1-4L16.5 3.8Z"/>',
    'ellipsis-h': '<circle cx="5.5" cy="12" r="1.5" fill="currentColor" stroke="none"/><circle cx="12" cy="12" r="1.5" fill="currentColor" stroke="none"/><circle cx="18.5" cy="12" r="1.5" fill="currentColor" stroke="none"/>',
    'ellipsis-v': '<circle cx="12" cy="5.5" r="1.5" fill="currentColor" stroke="none"/><circle cx="12" cy="12" r="1.5" fill="currentColor" stroke="none"/><circle cx="12" cy="18.5" r="1.5" fill="currentColor" stroke="none"/>',
    'envelope': '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
    'exchange-alt': '<path d="M6.5 7.5h12l-3-3M17.5 16.5h-12l3 3"/>',
    'exclamation-circle': '<circle class="ico-accent" cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="9"/><path d="M12 7.5v5M12 16.2h.01"/>',
    'exclamation-triangle': '<path class="ico-accent" d="M10.3 3.9 1.8 18.5A2 2 0 0 0 3.5 21.5h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M10.3 3.9 1.8 18.5A2 2 0 0 0 3.5 21.5h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4.5M12 17h.01"/>',
    'external-link-alt': '<path d="M14 4h6v6M20 4 10 14"/><path d="M18 13v5a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h5"/>',
    'eye': '<path d="M2.5 12s3.5-6.5 9.5-6.5 9.5 6.5 9.5 6.5-3.5 6.5-9.5 6.5S2.5 12 2.5 12Z"/><circle cx="12" cy="12" r="2.8"/>',
    'eye-slash': '<path d="M3 3l18 18"/><path d="M10.6 10.6a2.8 2.8 0 0 0 3.8 3.8"/><path d="M6.6 6.6C4.2 8.2 2.5 12 2.5 12s3.5 6.5 9.5 6.5c1.9 0 3.6-.6 5-1.4M10.2 5.7A9.4 9.4 0 0 1 12 5.5c6 0 9.5 6.5 9.5 6.5a15.4 15.4 0 0 1-2.5 3.4"/>',
    'file-alt': '<path class="ico-accent" d="M6 3h8l4 4v14H6V3Z"/><path d="M6 3h8l4 4v14H6V3Z"/><path d="M14 3v4h4M9 11.5h6M9 15h6M9 18h3.5"/>',
    'file-contract': '<path class="ico-accent" d="M6 3h8l4 4v14H6V3Z"/><path d="M6 3h8l4 4v14H6V3Z"/><path d="M14 3v4h4M9 10.5h6M9 13.5h4M9.2 17.5c.7-.8 1.4.8 2.1 0 .6-.7 1.3.7 2 0"/>',
    'file-csv': '<path d="M6 3h8l4 4v14H6V3Z"/><path d="M14 3v4h4M9 12h6M9 15.5h6M12 12v7"/>',
    'file-excel': '<path d="M6 3h8l4 4v14H6V3Z"/><path d="M14 3v4h4m-8 4.5 4 5m0-5-4 5"/>',
    'file-export': '<path d="M14 3H6v18h12v-5"/><path d="M14 3v4h4M12 12h9m0 0-3-3m3 3-3 3"/>',
    'file-import': '<path d="M14 3H6v18h12v-5"/><path d="M14 3v4h4M21 12h-9m0 0 3-3m-3 3 3 3"/>',
    'file-invoice': '<path class="ico-accent" d="M5.5 3h9l4 4v14h-13V3Z"/><path d="M5.5 3h9l4 4v14h-13V3Z"/><path d="M14.5 3v4h4M8.5 11h7M8.5 14.5h7M8.5 18h4"/>',
    'file-invoice-dollar': '<path class="ico-accent" d="M5.5 3h9l4 4v14h-13V3Z"/><path d="M5.5 3h9l4 4v14h-13V3Z"/><path d="M14.5 3v4h4M12 9.5v8.5M14.2 11.4c0-.9-1-1.5-2.2-1.5s-2.2.6-2.2 1.5 1 1.3 2.2 1.6 2.2.7 2.2 1.6-1 1.6-2.2 1.6-2.2-.6-2.2-1.6"/>',
    'file-signature': '<path d="M14 3H6v18h12v-6.5M14 3v4h4"/><path d="m14.5 12.5 4-4 1.8 1.8-4 4-2.5.7.7-2.5ZM8.5 17.5h3"/>',
    'filter': '<path d="M4 5.5h16l-6.2 7.2V19l-3.6-1.8v-4.5L4 5.5Z"/>',
    'folder': '<path class="ico-accent" d="M3.5 6.5A2 2 0 0 1 5.5 4.5h4l2 2h7a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2v-11Z"/><path d="M3.5 6.5A2 2 0 0 1 5.5 4.5h4l2 2h7a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2v-11Z"/>',
    'globe': '<circle class="ico-accent" cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="9"/><ellipse cx="12" cy="12" rx="4" ry="9"/><path d="M3.5 9h17M3.5 15h17"/>',
    'hand-holding-dollar': '<circle cx="12" cy="6.5" r="3"/><path d="M12 5v3M4 16.5l4.2-2.2h4.6a1.5 1.5 0 0 1 0 3H10.5M4 19.5h10l5.5-2.5a1.4 1.4 0 0 0-1.1-2.5L13 17"/>',
    'handshake': '<path class="ico-accent" d="m4 11 4-4 4 2.5L16 7l4 4-6.5 6.5a2 2 0 0 1-2.8 0L4 11Z"/><path d="M2.5 12 7 7.5l3.5 2L14 6l7.5 6M7 14l2 2m1.5-1.5 2 2m1.5-1.5 1.5 1.5M4 12l6.5 6.5a2 2 0 0 0 2.8 0L20 12"/>',
    'headset': '<path d="M4 13a8 8 0 0 1 16 0"/><rect x="3.5" y="13" width="3.5" height="5.5" rx="1.5"/><rect x="17" y="13" width="3.5" height="5.5" rx="1.5"/><path d="M19 18.5a3 3 0 0 1-3 2.5h-2.5"/>',
    'history': '<path d="M3.5 12a8.5 8.5 0 1 0 2.5-6L3.5 8.5"/><path d="M3.5 4v4.5H8M12 7.5V12l3 2"/>',
    'home': '<path class="ico-accent" d="M4 11 12 4l8 7v8a1.5 1.5 0 0 1-1.5 1.5h-13A1.5 1.5 0 0 1 4 19v-8Z"/><path d="M3 11.2 12 3.5l9 7.7M5.5 9.5v9.5a1.5 1.5 0 0 0 1.5 1.5h10a1.5 1.5 0 0 0 1.5-1.5V9.5"/><path d="M9.5 20.5v-6h5v6"/>',
    'hourglass-half': '<path d="M6.5 3.5h11M6.5 20.5h11M8 3.5v3.2a4 4 0 0 0 1.8 3.3L12 11.5l2.2-1.5A4 4 0 0 0 16 6.7V3.5M8 20.5v-3.2a4 4 0 0 1 1.8-3.3L12 12.5l2.2 1.5a4 4 0 0 1 1.8 3.3v3.2"/>',
    'id-badge': '<rect class="ico-accent" x="5" y="3" width="14" height="18" rx="2"/><rect x="5" y="3" width="14" height="18" rx="2"/><circle cx="12" cy="10.5" r="2.2"/><path d="M8.5 17a3.5 3.5 0 0 1 7 0M10 6h4"/>',
    'id-card': '<rect x="3" y="5" width="18" height="14" rx="2.5"/><circle cx="9" cy="11" r="2"/><path d="M6.2 16a3 3 0 0 1 5.6 0M14 10h4M14 14h3"/>',
    'image': '<rect class="ico-accent" x="3.5" y="4.5" width="17" height="15" rx="2"/><rect x="3.5" y="4.5" width="17" height="15" rx="2"/><circle cx="8.5" cy="9.5" r="1.5"/><path d="m20.5 15.5-5-5-8 9"/>',
    'info-circle': '<circle class="ico-accent" cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="9"/><path d="M12 11v5.5M12 7.8h.01"/>',
    'key': '<circle class="ico-accent" cx="8.5" cy="14.5" r="4"/><circle cx="8.5" cy="14.5" r="4"/><path d="m11.5 11.5 8.5-8.5M16.5 6.5l3 3M14 9l2.5 2.5"/>',
    'landmark': '<path class="ico-accent" d="M3 9.5 12 4l9 5.5H3Z"/><path d="M3 9.5 12 4l9 5.5H3Z"/><path d="M5.5 9.5V17M9.8 9.5V17M14.2 9.5V17M18.5 9.5V17M3 20h18M4 17h16"/>',
    'link': '<path d="M10 14a4.5 4.5 0 0 0 6.4 0l2.8-2.8a4.5 4.5 0 0 0-6.4-6.4L11.5 6M14 10a4.5 4.5 0 0 0-6.4 0l-2.8 2.8a4.5 4.5 0 0 0 6.4 6.4L12.5 18"/>',
    'list': '<path d="M9 6.5h11M9 12h11M9 17.5h11"/><circle cx="4.8" cy="6.5" r="1" fill="currentColor" stroke="none"/><circle cx="4.8" cy="12" r="1" fill="currentColor" stroke="none"/><circle cx="4.8" cy="17.5" r="1" fill="currentColor" stroke="none"/>',
    'lock': '<rect class="ico-accent" x="4.5" y="10.5" width="15" height="10" rx="2"/><rect x="4.5" y="10.5" width="15" height="10" rx="2"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/>',
    'magic': '<path d="m4 20 11.5-11.5 2 2L6 22l-2-2ZM15 4v3M13.5 5.5h3M19.5 9.5v2M18.5 10.5h2"/>',
    'map-marker-alt': '<path class="ico-accent" d="M12 21s-6.5-5.6-6.5-10.8a6.5 6.5 0 1 1 13 0C18.5 15.4 12 21 12 21Z"/><path d="M12 21s-6.5-5.6-6.5-10.8a6.5 6.5 0 1 1 13 0C18.5 15.4 12 21 12 21Z"/><circle cx="12" cy="10.2" r="2.4"/>',
    'minus': '<path d="M5 12h14"/>',
    'mobile-alt': '<rect class="ico-accent" x="6.5" y="2.8" width="11" height="18.4" rx="2.2"/><rect x="6.5" y="2.8" width="11" height="18.4" rx="2.2"/><path d="M11 17.8h2"/>',
    'money-bill': '<rect class="ico-accent" x="2.5" y="6" width="19" height="12" rx="2"/><rect x="2.5" y="6" width="19" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 9.5h.01M18 14.5h.01"/>',
    'money-bill-wave': '<path class="ico-accent" d="M2.5 8c3.5-2 6 2 9.5 0s6-2 9.5 0v9c-3.5-2-6 2-9.5 0s-6-2-9.5 0V8Z"/><path d="M2.5 8c3.5-2 6 2 9.5 0s6-2 9.5 0v9c-3.5-2-6 2-9.5 0s-6-2-9.5 0V8Z"/><circle cx="12" cy="12.5" r="2.2"/>',
    'moon': '<path class="ico-accent" d="M20.2 14.6A8.5 8.5 0 1 1 9.4 3.8a6.6 6.6 0 0 0 10.8 10.8Z"/><path d="M20.2 14.6A8.5 8.5 0 1 1 9.4 3.8a6.6 6.6 0 0 0 10.8 10.8Z"/>',
    'motorcycle': '<circle cx="6" cy="16.5" r="3"/><circle cx="18" cy="16.5" r="3"/><path d="M6 16.5h4.5l3-5.5H17l1 5.5M11.5 11h4l1-3h-2M8 11h3"/>',
    'mouse-pointer': '<path class="ico-accent" d="m5 3.5 13 6.2-5.6 1.8L10.6 17 5 3.5Z"/><path d="m5 3.5 13 6.2-5.6 1.8L10.6 17 5 3.5Z"/><path d="m12.4 11.5 5 5"/>',
    'network-wired': '<rect x="9" y="3.5" width="6" height="5" rx="1"/><rect x="2.5" y="15.5" width="6" height="5" rx="1"/><rect x="15.5" y="15.5" width="6" height="5" rx="1"/><path d="M12 8.5V12M5.5 15.5V12h13v3.5"/>',
    'paper-plane': '<path class="ico-accent" d="m21 3-9.5 18-2.8-7.7L1 10.5 21 3Z"/><path d="m21 3-9.5 18-2.8-7.7L1 10.5 21 3Z"/><path d="M21 3 8.7 13.3"/>',
    'paste': '<rect x="5" y="4.5" width="12" height="15" rx="1.8"/><path d="M8.5 3h5v3h-5z"/><rect x="11" y="10" width="8.5" height="10.5" rx="1.5" fill="#fff" opacity=".001"/><rect x="11" y="10" width="8.5" height="10.5" rx="1.5"/>',
    'pen': '<path d="M15.8 4.2a2.2 2.2 0 0 1 3.1 3.1L8.5 17.7 4 19l1.3-4.5L15.8 4.2Z"/>',
    'percent': '<path d="M19 5 5 19"/><circle cx="7" cy="7" r="2.2"/><circle cx="17" cy="17" r="2.2"/>',
    'phone': '<path d="M21 16.4v2.8a1.8 1.8 0 0 1-2 1.8 17.6 17.6 0 0 1-7.7-2.7 17.4 17.4 0 0 1-5.4-5.4A17.6 17.6 0 0 1 3.2 5.2a1.8 1.8 0 0 1 1.8-2h2.8a1.8 1.8 0 0 1 1.8 1.5c.1.9.3 1.7.6 2.5a1.8 1.8 0 0 1-.4 1.9L8.6 10.3a14.4 14.4 0 0 0 5.4 5.4l1.2-1.2a1.8 1.8 0 0 1 1.9-.4c.8.3 1.6.5 2.5.6a1.8 1.8 0 0 1 1.4 1.7Z"/>',
    'play': '<path class="ico-accent" d="M7 4.5 19 12 7 19.5V4.5Z"/><path d="M7 4.5 19 12 7 19.5V4.5Z"/>',
    'plug-circle-bolt': '<path d="M9 3v5M15 3v5M7 8h10v3.5a5 5 0 0 1-5 5h0a5 5 0 0 1-5-5V8ZM12 16.5V21"/>',
    'plug-circle-xmark': '<path d="M9 3v5M15 3v5M7 8h10v3a5 5 0 0 1-2.5 4.3M11.5 16A5 5 0 0 1 7 11V8M15 16l4 4m0-4-4 4"/>',
    'plus': '<path d="M12 5v14M5 12h14"/>',
    'plus-circle': '<circle class="ico-accent" cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/>',
    'power-off': '<path d="M12 3.5v8M7 6.5a8 8 0 1 0 10 0"/>',
    'print': '<path d="M6.5 9V3.5h11V9"/><rect class="ico-accent" x="3" y="9" width="18" height="8" rx="2"/><rect x="3" y="9" width="18" height="8" rx="2"/><rect x="6.5" y="14" width="11" height="6.5" rx="1"/>',
    'qrcode': '<rect x="3.5" y="3.5" width="6.5" height="6.5" rx="1"/><rect x="14" y="3.5" width="6.5" height="6.5" rx="1"/><rect x="3.5" y="14" width="6.5" height="6.5" rx="1"/><path d="M14 14h2.5v2.5H14zM18 14h2.5v2.5H18zM14 18h6.5v2.5H14z"/>',
    'receipt': '<path class="ico-accent" d="M5 3h14v18l-2.3-1.6L14.3 21 12 19.4 9.7 21l-2.4-1.6L5 21V3Z"/><path d="M5 3h14v18l-2.3-1.6L14.3 21 12 19.4 9.7 21l-2.4-1.6L5 21V3Z"/><path d="M8.5 8h7M8.5 12h7M8.5 16h4"/>',
    'redo': '<path d="M19.5 10a8 8 0 1 0-1.8 6.8"/><path d="M19.5 4.5V10H14"/>',
    'router': '<rect class="ico-accent" x="3" y="13" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 16.5h.01M10.5 16.5h.01M16.5 13V9M13.5 6.8a4.5 4.5 0 0 1 6 0M11.5 4.5a7.5 7.5 0 0 1 10 0"/>',
    'satellite-dish': '<path d="M4.5 13.5a7 7 0 0 0 9.9 0L4.5 3.6a7 7 0 0 0 0 9.9ZM9.5 8.5l4-4M14.5 5a4.5 4.5 0 0 1 4.5 4.5M14.5 2a7.5 7.5 0 0 1 7.5 7.5M9.5 15.5l-2 5h6l-2-5"/>',
    'save': '<path class="ico-accent" d="M5 3.5h11l4 4v11.5a1.5 1.5 0 0 1-1.5 1.5H5a1.5 1.5 0 0 1-1.5-1.5V5A1.5 1.5 0 0 1 5 3.5Z"/><path d="M5 3.5h11l4 4v11.5a1.5 1.5 0 0 1-1.5 1.5H5a1.5 1.5 0 0 1-1.5-1.5V5A1.5 1.5 0 0 1 5 3.5Z"/><path d="M7.5 3.5V9h8V3.5M7.5 20.5v-6h9v6"/>',
    'scroll': '<path d="M8 4h10a2.5 2.5 0 0 1 2.5 2.5v2H16M6 4a2.5 2.5 0 0 0-2.5 2.5V18A2.5 2.5 0 0 0 6 20.5h11.5a2.5 2.5 0 0 0 2.5-2.5H8.5"/><path d="M8 4v14a2.5 2.5 0 0 1-2.5 2.5M11 9.5h4.5M11 13h4.5"/>',
    'search': '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.8-3.8"/>',
    'server': '<rect class="ico-accent" x="3.5" y="4" width="17" height="6.5" rx="1.5"/><rect x="3.5" y="4" width="17" height="6.5" rx="1.5"/><rect x="3.5" y="13.5" width="17" height="6.5" rx="1.5"/><path d="M7.5 7.2h.01M7.5 16.8h.01M11 7.2h6M11 16.8h6"/>',
    'share-alt': '<circle cx="18" cy="5.5" r="2.5"/><circle cx="6" cy="12" r="2.5"/><circle cx="18" cy="18.5" r="2.5"/><path d="m8.2 10.7 7.6-4M8.2 13.3l7.6 4"/>',
    'shield-alt': '<path class="ico-accent" d="M12 3 4.5 6v5.8c0 4.6 3.1 7.9 7.5 9.2 4.4-1.3 7.5-4.6 7.5-9.2V6L12 3Z"/><path d="M12 3 4.5 6v5.8c0 4.6 3.1 7.9 7.5 9.2 4.4-1.3 7.5-4.6 7.5-9.2V6L12 3Z"/>',
    'shield-check': '<path class="ico-accent" d="M12 3 4.5 6v5.8c0 4.6 3.1 7.9 7.5 9.2 4.4-1.3 7.5-4.6 7.5-9.2V6L12 3Z"/><path d="M12 3 4.5 6v5.8c0 4.6 3.1 7.9 7.5 9.2 4.4-1.3 7.5-4.6 7.5-9.2V6L12 3Z"/><path d="m9 12 2 2 4-4"/>',
    'sign-in-alt': '<path d="M14 4h4a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-4"/><path d="M10 16l4-4-4-4M14 12H4"/>',
    'sign-out-alt': '<path d="M10 4H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h4"/><path d="m14.5 16 4-4-4-4M18.5 12H9"/>',
    'sleep': '<path d="M4.5 7h5l-5 6h5M13.5 11.5h6l-6 6h6"/>',
    'sliders-h': '<path d="M4 6.5h6M14 6.5h6M4 12h10M18 12h2M4 17.5h4M12 17.5h8"/><circle cx="12" cy="6.5" r="2"/><circle cx="16" cy="12" r="2"/><circle cx="10" cy="17.5" r="2"/>',
    'spinner': '<path d="M12 3.5a8.5 8.5 0 1 1-6.5 3" stroke-width="2.1"/>',
    'star': '<path class="ico-accent" d="m12 3.5 2.7 5.5 6 .9-4.4 4.2 1 6L12 17.2 6.7 20l1-6L3.3 9.9l6-.9L12 3.5Z"/><path d="m12 3.5 2.7 5.5 6 .9-4.4 4.2 1 6L12 17.2 6.7 20l1-6L3.3 9.9l6-.9L12 3.5Z"/>',
    'sun': '<circle class="ico-accent" cx="12" cy="12" r="4"/><circle cx="12" cy="12" r="4"/><path d="M12 3v2M12 19v2M3 12h2M19 12h2m-3.6-5.4 1.4-1.4M5.2 18.8l1.4-1.4m0-10.8L5.2 5.2m13.6 13.6-1.4-1.4"/>',
    'sync': '<path d="M20 11a8 8 0 0 0-14.3-4.8L3.5 8.5M3.5 4v4.5H8"/><path d="M4 13a8 8 0 0 0 14.3 4.8l2.2-2.3M20.5 20v-4.5H16"/>',
    'table': '<rect x="3.5" y="4.5" width="17" height="15" rx="2"/><path d="M3.5 9.5h17M3.5 14.5h17M9.5 9.5v10"/>',
    'tag': '<path d="M4 12.2V5.5A1.5 1.5 0 0 1 5.5 4h6.7L20 11.8a1.8 1.8 0 0 1 0 2.5L14.3 20a1.8 1.8 0 0 1-2.5 0L4 12.2Z"/><circle cx="8.5" cy="8.5" r="1.2" fill="currentColor" stroke="none"/>',
    'times': '<path d="M18 6 6 18M6 6l12 12"/>',
    'times-circle': '<circle class="ico-accent" cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="9"/><path d="m9 9 6 6m0-6-6 6"/>',
    'trash': '<path d="M4 6.5h16M9.5 6.5v-2a1 1 0 0 1 1-1h3a1 1 0 0 1 1 1v2M6.5 6.5l.8 12.5a2 2 0 0 0 2 1.8h5.4a2 2 0 0 0 2-1.8l.8-12.5M10 11v5.5M14 11v5.5"/>',
    'undo': '<path d="M4.5 10a8 8 0 1 1 1.8 6.8"/><path d="M4.5 4.5V10H10"/>',
    'unlock': '<rect x="4.5" y="10.5" width="15" height="10" rx="2"/><path d="M8 10.5V7.5a4 4 0 0 1 7.6-1.7"/>',
    'upload': '<path d="M12 15.5V4.5m0 0-4.2 4.2M12 4.5l4.2 4.2"/><path d="M4.5 19.5h15"/>',
    'user': '<circle class="ico-accent" cx="12" cy="8" r="3.6"/><circle cx="12" cy="8" r="3.6"/><path d="M5 20a7 7 0 0 1 14 0"/>',
    'user-check': '<circle cx="9.5" cy="8" r="3.5"/><path d="M3.5 20a6 6 0 0 1 12 0"/><path d="m16.5 12.5 2 2 3.5-3.8"/>',
    'user-clock': '<circle class="ico-accent" cx="9.5" cy="8" r="3.5"/><circle cx="9.5" cy="8" r="3.5"/><path d="M3.5 20a6 6 0 0 1 9.5-4.9"/><circle cx="17.5" cy="15.5" r="4"/><path d="M17.5 13.5v2l1.3 1"/>',
    'user-cog': '<circle cx="9.5" cy="8" r="3.5"/><path d="M3.5 20a6 6 0 0 1 9.2-4.8"/><circle cx="17.5" cy="15.5" r="2.2"/><path d="M17.5 11.8v1.2m0 5v1.2m3.7-3.7H20m-5 0h-1.2m6.3-2.6-.9.9m-3.4 3.4-.9.9m5.2 0-.9-.9m-3.4-3.4-.9-.9"/>',
    'user-edit': '<circle cx="9.5" cy="8" r="3.5"/><path d="M3.5 20a6 6 0 0 1 9-5"/><path d="m15.5 17.5 4.2-4.2 1.8 1.8-4.2 4.2-2.3.5.5-2.3Z"/>',
    'user-lock': '<circle cx="9.5" cy="8" r="3.5"/><path d="M3.5 20a6 6 0 0 1 8.5-5"/><rect x="14.5" y="15" width="6.5" height="5.5" rx="1"/><path d="M16 15v-1.5a1.75 1.75 0 0 1 3.5 0V15"/>',
    'user-plus': '<circle class="ico-accent" cx="9.5" cy="8" r="3.5"/><circle cx="9.5" cy="8" r="3.5"/><path d="M3.5 20a6 6 0 0 1 12 0"/><path d="M18.5 8.5v5.5M15.8 11.2h5.4"/>',
    'user-shield': '<circle cx="9.5" cy="8" r="3.5"/><path d="M3.5 20a6 6 0 0 1 8.8-5"/><path d="M17.5 12.2 14 13.5v3c0 2.1 1.4 3.5 3.5 4.2 2.1-.7 3.5-2.1 3.5-4.2v-3l-3.5-1.3Z"/>',
    'user-tag': '<circle cx="9.5" cy="8" r="3.5"/><path d="M3.5 20a6 6 0 0 1 8.2-5"/><path d="M14.5 16.5v-3h3l3.5 3.5-3 3-3.5-3.5Z"/>',
    'users': '<circle class="ico-accent" cx="9" cy="8.5" r="3.2"/><circle cx="9" cy="8.5" r="3.2"/><path d="M3.5 19.5a5.5 5.5 0 0 1 11 0"/><circle cx="16.5" cy="9.2" r="2.5"/><path d="M15.8 14a4.6 4.6 0 0 1 4.7 4.6"/>',
    'vault': '<rect class="ico-accent" x="3.5" y="4.5" width="17" height="14" rx="2"/><rect x="3.5" y="4.5" width="17" height="14" rx="2"/><circle cx="12" cy="11.5" r="3"/><path d="M12 10v1.5l1 1M7 18.5v2M17 18.5v2"/>',
    'wallet': '<path class="ico-accent" d="M4 6.5h15a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-9a2 2 0 0 1 2-2Z"/><path d="M4 7.5A2 2 0 0 1 6 5.5h11a1.5 1.5 0 0 1 1.5 1.5v1"/><rect x="3" y="8" width="18" height="11.5" rx="2"/><path d="M15.5 13.8h3.5"/>',
    'whatsapp': '<path class="ico-accent" d="M12 3a9 9 0 0 0-7.8 13.5L3 21l4.6-1.2A9 9 0 1 0 12 3Z"/><path d="M12 3a9 9 0 0 0-7.8 13.5L3 21l4.6-1.2A9 9 0 1 0 12 3Z"/><path d="M9.3 8.8c-.3-.6-.6-.6-.9-.6h-.7c-.2 0-.6.1-.9.5-.3.4-1 1-1 2.4s1.1 2.8 1.2 3c.1.2 2 3.1 4.9 4.2 2.4.9 2.9.8 3.4.7.5-.1 1.7-.7 1.9-1.4.2-.7.2-1.3.2-1.4-.1-.1-.3-.2-.7-.4l-1.9-.9c-.3-.1-.5-.2-.7.2l-.8 1c-.1.2-.3.2-.6.1-.3-.1-1.3-.5-2.4-1.5-.9-.8-1.5-1.8-1.7-2.1-.2-.3 0-.5.1-.6l.5-.6c.2-.2.2-.3.3-.5 0-.2 0-.4-.1-.5l-.8-1.8Z" fill="currentColor" stroke="none"/>',
    'wifi': '<circle class="ico-accent" cx="12" cy="12" r="9"/><path d="M2.5 8.8a15.5 15.5 0 0 1 19 0"/><path d="M5.8 12.4a10.5 10.5 0 0 1 12.4 0"/><path d="M9.1 16a5.5 5.5 0 0 1 5.8 0"/><circle cx="12" cy="19.2" r="1" fill="currentColor" stroke="none"/>',
    'wrench': '<path d="M14.7 6.3a4.5 4.5 0 0 0-5.8 5.8L4 17l3 3 4.9-4.9a4.5 4.5 0 0 0 5.8-5.8l-2.6 2.6-2.8-2.8 2.4-2.8Z"/>'
  };

  var ALIASES = {
    'boxes-stacked': 'boxes',
    'bullhorn': 'bell',
    'calendar-alt': 'calendar',
    'file-pdf': 'file-alt',
    'hourglass-start': 'hourglass-half',
    'phone-alt': 'phone',
    'rotate-right': 'redo',
    'sync-alt': 'sync',
    'tools': 'wrench',
    'trash-alt': 'trash',
    'triangle-exclamation': 'exclamation-triangle'
  };

  var FALLBACK_ICON = '<circle cx="12" cy="12" r="8"/><path d="M12 8.5v4M12 15.5h.01"/>';

  function resolveIcon(name) {
    if (!name) return '';
    if (ICONS[name]) return ICONS[name];
    var alias = ALIASES[name];
    if (alias && ICONS[alias]) return ICONS[alias];
    return '';
  }

  function hasIcon(name) {
    return resolveIcon(name) !== '';
  }

  function extractIconName(el) {
    if (!el || !el.classList) return '';
    for (var i = 0; i < el.classList.length; i++) {
      var cls = el.classList[i];
      if (cls.indexOf('fa-') !== 0 || MODIFIERS[cls]) continue;
      return cls.slice(3);
    }
    return '';
  }

  function isIconCandidate(el) {
    if (!el || !el.tagName) return false;
    var tag = el.tagName.toLowerCase();
    if (tag !== 'i' && tag !== 'span') return false;
    if (!el.className || typeof el.className !== 'string') return false;
    return el.className.indexOf('fa-') !== -1;
  }

  function hydrateElement(el) {
    if (!isIconCandidate(el)) return;
    var name = extractIconName(el);
    if (!name) return;

    var first = el.firstElementChild;
    if (
      el.getAttribute('data-eb-icon') === name &&
      first &&
      first.tagName &&
      first.tagName.toLowerCase() === 'svg'
    ) {
      return;
    }

    var body = resolveIcon(name) || FALLBACK_ICON;
    if (!el.classList.contains('eb-ico-host')) {
      el.classList.add('eb-ico-host');
    }
    el.setAttribute('data-eb-icon', name);
    if (!el.hasAttribute('aria-label') && !el.hasAttribute('title')) {
      el.setAttribute('aria-hidden', 'true');
    }
    el.innerHTML = '<svg class="eb-ico" viewBox="0 0 24 24" aria-hidden="true">' + body + '</svg>';
  }

  function hydrate(scope) {
    var ctx = scope || (typeof document !== 'undefined' ? document : null);
    if (!ctx) return;
    if (ctx.nodeType === 1 && isIconCandidate(ctx)) {
      hydrateElement(ctx);
    }
    if (ctx.querySelectorAll) {
      var list = ctx.querySelectorAll('i[class*="fa-"], span[class*="fa-"]');
      for (var i = 0; i < list.length; i++) {
        hydrateElement(list[i]);
      }
    }
  }

  root.ebIcons = {
    hydrate: hydrate,
    resolve: resolveIcon,
    has: hasIcon,
    names: Object.keys(ICONS).concat(Object.keys(ALIASES))
  };

  if (typeof document !== 'undefined' && document.documentElement) {
    hydrate(document);
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', function () {
        hydrate(document);
      });
    }
    if (typeof MutationObserver !== 'undefined') {
      var observer = new MutationObserver(function (mutations) {
        for (var i = 0; i < mutations.length; i++) {
          var m = mutations[i];
          if (m.type === 'attributes') {
            hydrateElement(m.target);
          } else if (m.addedNodes && m.addedNodes.length) {
            for (var j = 0; j < m.addedNodes.length; j++) {
              var node = m.addedNodes[j];
              if (node && node.nodeType === 1) hydrate(node);
            }
          }
        }
      });
      observer.observe(document.documentElement, {
        childList: true,
        subtree: true,
        attributes: true,
        attributeFilter: ['class']
      });
    }
  }
})(typeof window !== 'undefined' ? window : globalThis);
