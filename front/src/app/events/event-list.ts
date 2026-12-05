import { CurrencyPipe, DatePipe } from '@angular/common';
import { Component, computed, inject, input, OnInit, signal } from '@angular/core';
import { forkJoin } from 'rxjs';
import {
  apiErrorMessage,
  RegistrationItem,
  RegistrationService,
} from '../registrations/registration.service';
import { EventItem, EventService } from './event.service';

@Component({
  selector: 'app-event-list',
  imports: [CurrencyPipe, DatePipe],
  template: `
    <h1>Événements à venir</h1>

    @if (payment() === 'success') {
      <p class="notice notice-ok" role="status">
        Paiement reçu. Ton inscription sera confirmée dans quelques secondes (dès que Stripe nous le
        confirme).
      </p>
    } @else if (payment() === 'cancel') {
      <p class="notice" role="status">
        Paiement annulé. Ta place reste réservée 30 minutes : clique sur « Payer » pour réessayer.
      </p>
    }

    @if (error()) {
      <p class="error" role="alert">{{ error() }}</p>
    } @else if (events() === null) {
      <p>Chargement…</p>
    } @else {
      <ul class="cards">
        @for (event of events(); track event.id) {
          @let registration = registrationFor(event);
          <li class="card">
            <h2>{{ event.title }}</h2>
            <p>{{ event.startsAt | date: 'EEEE d MMMM y, HH:mm' }} · {{ event.location }}</p>
            <p class="price">
              {{ event.free ? 'Gratuit' : (event.price / 100 | currency: 'EUR') }}
            </p>

            <p class="places">
              @if (registration?.status === 'pending_payment') {
                <span class="badge badge-wait">Paiement en attente</span>
              } @else if (registration?.status === 'paid') {
                <span class="badge badge-ok">Payé</span>
              } @else if (registration) {
                <span class="badge badge-ok">Inscrit</span>
              }
              @if (event.remainingPlaces === 0) {
                <span class="badge badge-full">Complet</span>
              }
              <span class="muted">
                {{ event.remainingPlaces }} / {{ event.capacity }} places restantes
              </span>
            </p>

            @if (registration?.status === 'pending_payment' && registration?.checkoutUrl) {
              <a class="button" [href]="registration?.checkoutUrl">Payer</a>
            }
            @if (registration?.ticketReady) {
              <button type="button" class="secondary" (click)="downloadTicket(registration)">
                Mon billet
              </button>
            }
            @if (registration) {
              <button
                type="button"
                class="secondary"
                [disabled]="busy() === event.id"
                (click)="cancel(event, registration)"
              >
                Annuler mon inscription
              </button>
            } @else {
              <button
                type="button"
                [disabled]="busy() === event.id || event.remainingPlaces === 0"
                (click)="register(event)"
              >
                {{ event.free ? "S'inscrire" : "S'inscrire et payer" }}
              </button>
            }

            @if (actionErrors()[event.id]; as message) {
              <p class="error" role="alert">{{ message }}</p>
            }
          </li>
        } @empty {
          <li>Aucun événement pour le moment.</li>
        }
      </ul>
    }
  `,
})
export class EventList implements OnInit {
  private readonly eventService = inject(EventService);
  private readonly registrationService = inject(RegistrationService);

  /** ?payment=success|cancel, ajouté par Stripe au retour du paiement (withComponentInputBinding). */
  readonly payment = input<string>();

  protected readonly events = signal<EventItem[] | null>(null);
  protected readonly registrations = signal<RegistrationItem[]>([]);
  protected readonly error = signal<string | null>(null);
  /** Id de l'événement dont une action est en cours (bouton désactivé). */
  protected readonly busy = signal<number | null>(null);
  /** Message d'erreur affiché sous la carte de l'événement concerné. */
  protected readonly actionErrors = signal<Record<number, string>>({});

  /** Mes inscriptions indexées par IRI d'événement ("/api/events/3"). */
  private readonly registrationsByEvent = computed(
    () => new Map(this.registrations().map((r) => [r.event, r])),
  );

  constructor() {
    this.load();
  }

  ngOnInit(): void {
    if (this.payment() === 'success') {
      // Le webhook Stripe arrive en général une à deux secondes après le retour du navigateur
      setTimeout(() => this.load(), 3000);
    }
  }

  protected registrationFor(event: EventItem): RegistrationItem | undefined {
    return this.registrationsByEvent().get(`/api/events/${event.id}`);
  }

  protected register(event: EventItem): void {
    this.startAction(event.id);
    this.registrationService.register(event.id).subscribe({
      next: (registration) => {
        if (registration.checkoutUrl) {
          // Événement payant : direction la page de paiement Stripe
          window.location.href = registration.checkoutUrl;
          return;
        }
        this.registrations.update((list) => [...list, registration]);
        this.updatePlaces(event.id, -1);
        this.busy.set(null);
      },
      error: (err) => this.failAction(event.id, err),
    });
  }

  protected cancel(event: EventItem, registration: RegistrationItem): void {
    this.startAction(event.id);
    this.registrationService.cancel(registration.id).subscribe({
      next: () => {
        this.registrations.update((list) => list.filter((r) => r.id !== registration.id));
        this.updatePlaces(event.id, +1);
        this.busy.set(null);
      },
      error: (err) => this.failAction(event.id, err),
    });
  }

  protected downloadTicket(registration: RegistrationItem): void {
    this.registrationService.downloadTicket(registration.id).subscribe({
      next: (pdf) => {
        // Le navigateur ne peut pas télécharger directement (le JWT est dans un en-tête) :
        // on crée un lien temporaire vers le PDF reçu, et on le « clique ».
        const url = URL.createObjectURL(pdf);
        const link = document.createElement('a');
        link.href = url;
        link.download = `billet-${registration.id}.pdf`;
        link.click();
        URL.revokeObjectURL(url);
      },
      error: (err) => this.failAction(this.eventIdOf(registration), err),
    });
  }

  private eventIdOf(registration: RegistrationItem): number {
    return Number(registration.event.split('/').pop());
  }

  /** Charge les événements et mes inscriptions en parallèle. */
  private load(): void {
    forkJoin({
      events: this.eventService.list(),
      registrations: this.registrationService.mine(),
    }).subscribe({
      next: ({ events, registrations }) => {
        this.events.set(events);
        this.registrations.set(registrations);
      },
      error: () =>
        this.error.set("Impossible de charger les événements. L'API est-elle démarrée ?"),
    });
  }

  private updatePlaces(eventId: number, delta: number): void {
    this.events.update((events) =>
      (events ?? []).map((e) =>
        e.id === eventId ? { ...e, remainingPlaces: e.remainingPlaces + delta } : e,
      ),
    );
  }

  private startAction(eventId: number): void {
    this.busy.set(eventId);
    this.actionErrors.update((errors) => ({ ...errors, [eventId]: '' }));
  }

  private failAction(eventId: number, err: unknown): void {
    this.busy.set(null);
    this.actionErrors.update((errors) => ({ ...errors, [eventId]: apiErrorMessage(err) }));
    // Quelqu'un a pu prendre la dernière place entre-temps : on resynchronise avec l'API.
    this.load();
  }
}
