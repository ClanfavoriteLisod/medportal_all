import { Component, computed, input } from '@angular/core';
import qrcode from 'qrcode-generator';

/** QR-код строки (ссылка входа пациента): SVG с белой подложкой и тихой зоной, читается камерой телефона в любой теме. */
@Component({
  selector: 'app-qr-code',
  template: `<svg [attr.viewBox]="'0 0 ' + view().size + ' ' + view().size" role="img" [attr.aria-label]="label()" shape-rendering="crispEdges">
    <rect [attr.width]="view().size" [attr.height]="view().size" fill="#fff" /><path [attr.d]="view().d" fill="#000" /></svg>`,
  host: { class: 'pv-qr' },
})
export class QrCode {
  value = input.required<string>();
  label = input<string>('QR');
  view = computed(() => {
    const q = qrcode(0, 'M');
    q.addData(this.value(), 'Byte');
    q.make();
    const n = q.getModuleCount();
    let d = '';
    for (let r = 0; r < n; r++) {
      for (let c = 0; c < n; c++) {
        if (q.isDark(r, c)) { d += `M${c + 4} ${r + 4}h1v1h-1z`; }
      }
    }
    return { d, size: n + 8 };
  });
}
