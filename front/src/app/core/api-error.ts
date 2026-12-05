import { HttpErrorResponse } from '@angular/common/http';

/**
 * Transforme une erreur HTTP en message lisible.
 * API Platform renvoie ses erreurs au format « problem+json » : le message est dans `detail`
 * (ex. « Cet événement est complet. »), c'est ce que l'API a écrit dans le State Processor.
 */
export function apiErrorMessage(error: unknown): string {
  if (!(error instanceof HttpErrorResponse)) {
    return 'Une erreur inattendue est survenue.';
  }
  if (error.status === 0) {
    return "L'API est injoignable. Réessayez dans un instant.";
  }
  // 4xx : refus métier (« complet », « déjà inscrit »...). 503 : service tiers indisponible (Stripe...).
  // Dans ces cas le message de l'API est écrit pour l'utilisateur. Une autre 5xx = bug : message générique.
  const detail = (error.error as { detail?: unknown } | null)?.detail;
  if (typeof detail === 'string' && detail !== '' && (error.status < 500 || error.status === 503)) {
    return detail;
  }
  return 'Le serveur a rencontré un problème. Réessayez plus tard.';
}
