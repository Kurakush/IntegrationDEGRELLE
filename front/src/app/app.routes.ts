import { Routes } from '@angular/router';
import { authGuard } from './core/auth.guard';
import { EventList } from './events/event-list';
import { Login } from './login/login';
import { PaymentReturn } from './payment/payment-return';

export const routes: Routes = [
  { path: 'login', component: Login, title: 'Connexion · EventFlow' },
  {
    path: 'events',
    component: EventList,
    canActivate: [authGuard],
    title: 'Événements · EventFlow',
  },
  {
    // Ticket 2 : retour de Stripe Checkout (success_url / cancel_url)
    path: 'payment/return',
    component: PaymentReturn,
    canActivate: [authGuard],
    title: 'Paiement · EventFlow',
  },
  { path: '', pathMatch: 'full', redirectTo: 'events' },
  { path: '**', redirectTo: 'events' },
];
