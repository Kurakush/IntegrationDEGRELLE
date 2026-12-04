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
  const detail = (error.error as { detail?: unknown } | null)?.detail;
  if (typeof detail === 'string' && detail !== '' && error.status < 500) {
    return detail;
  }
  return 'Le serveur a rencontré un problème. Réessayez plus tard.';
}
