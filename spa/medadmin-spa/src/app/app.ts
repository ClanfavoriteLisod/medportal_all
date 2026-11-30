import { Component, inject } from '@angular/core';
import { RouterOutlet } from '@angular/router';
import { Toasts } from './core/toast';
import { TPipe } from './core/t.pipe';
import { installDatepicker } from './core/datepicker';
import { Booklet } from './core/booklet';

/** Корень: страницы и всплывающие сообщения. Оболочка с меню — в Shell. */
@Component({
  selector: 'app-root',
  imports: [RouterOutlet, TPipe],
  templateUrl: './app.html',
})
export class App {
  toasts = inject(Toasts);
  booklet = inject(Booklet);
  constructor() { installDatepicker(); }
}
