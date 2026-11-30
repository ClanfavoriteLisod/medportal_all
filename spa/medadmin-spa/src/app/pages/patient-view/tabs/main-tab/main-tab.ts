import { Component, input } from '@angular/core';
import { PatientCard } from '../../../../core/models';
import { DtPipe, MisDatePipe } from '../../../../core/format';
import { TPipe } from '../../../../core/t.pipe';

/** Вкладка «Основне»: данные пациента, ответственные администраторы по карточкам и карточки в МИС. */
@Component({
  selector: 'app-main-tab',
  imports: [DtPipe, MisDatePipe, TPipe],
  templateUrl: './main-tab.html',
})
export class MainTab {
  patient = input.required<PatientCard>();

  cardData(c: PatientCard['cards'][number]): string {
    return [c.fullname, c.dob, c.email, c.address].filter((x) => !!x).join(' · ') || '—';
  }
}
