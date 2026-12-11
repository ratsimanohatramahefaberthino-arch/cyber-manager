@extends('layouts.cyber-manager', ['title' => 'Portail Captif — Cyber Manager'])

@section('content')
@php
    $clesGeneral = ['titre', 'titre_taille', 'message', 'titre_couleur', 'message_couleur', 'annonce_texte', 'annonce_fond', 'annonce_texte_color', 'footer_texte', 'logo'];
    $clesDesign  = ['police', 'fond_type', 'fond_couleur_1', 'fond_couleur_2', 'carte_couleur', 'carte_texte', 'bouton_fond', 'bouton_texte', 'bouton_rayon', 'accent_couleur'];
    $clesReseau  = ['portail_domaine', 'portail_ip_serveur', 'mikrotik_host', 'mikrotik_port', 'mikrotik_user', 'mikrotik_password'];

    $onglet = session('onglet', 'general');
    if ($errors->any()) {
        $onglet = $errors->hasAny($clesGeneral) ? 'general' : ($errors->hasAny($clesDesign) ? 'design' : ($errors->hasAny($clesReseau) ? 'reseau' : 'general'));
    }
    if (!in_array($onglet, ['general', 'design', 'reseau'], true)) {
        $onglet = 'general';
    }

    $form = [];
    foreach (\App\Services\PortailConfig::CHAMPS as $cle) {
        $form[$cle] = old($cle, $config[$cle]);
    }
    $form['titre_taille']    = (int) $form['titre_taille'];
    $form['bouton_rayon']    = (int) $form['bouton_rayon'];
    $form['annonce_active']  = (string) $form['annonce_active'] === '1';
    $form['portail_domaine'] = old('portail_domaine', $domaine);

    $payload = [
        'tab'            => $onglet,
        'form'           => $form,
        'logoUrl'        => $logoUrl,
        'tarif'          => $tarifTexte,
        'port'           => $port,
        'interfaces'     => $interfaces ?? [],
        'verrou'         => $verrou ?? ['actif' => false],
        'conflitServeur' => $conflitServeur ?? ['conflit' => false, 'mon_tag' => '', 'autre_tag' => null],
    ];

    $champ   = 'w-full rounded-lg border-slate-300 bg-white text-sm text-slate-900 shadow-sm placeholder:text-slate-400 focus:border-violet-500 focus:ring-violet-500 dark:border-slate-700 dark:bg-slate-900 dark:text-white';
    $label   = 'mb-1.5 block text-[13px] font-medium text-slate-700 dark:text-slate-300';
    $bouton2 = 'inline-flex items-center justify-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 shadow-xs hover:bg-slate-50 focus:outline-none dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200';
@endphp

<script>
document.addEventListener('alpine:init', () => {
    Alpine.data('studioPortail', (init) => ({
        tab: init.tab,
        mode: 'mobile',
        envoi: false,
        partant: false,
        form: init.form,
        initial: '',
        logoUrl: init.logoUrl,
        logoInitial: init.logoUrl,
        logoNom: '',
        logoErreur: '',
        supprimerLogo: false,
        tarif: init.tarif,
        port: init.port,
        interfaces: init.interfaces || [],
        routeursDetectes: [],
        verrou: init.verrou || { actif: false },
        verrouEnCours: false,
        verrouMessage: '',
        verrouStatut: null,
        verrouConflit: false,
        conflitServeur: init.conflitServeur || { conflit: false, mon_tag: '', autre_tag: null },
        priseControleEnCours: false,
        priseControleMessage: '',
        echelle: 1,
        detectionEnCours: false,
        detectionMessage: '',
        detectionStatut: null,

        get cadre() {
            return this.mode === 'mobile' ? { w: 399, h: 764 } : { w: 1000, h: 680 };
        },
        get rayonPreset() {
            const r = Number(this.form.bouton_rayon);
            return r <= 8 ? 'carre' : (r >= 40 ? 'pilule' : 'doux');
        },
        get urlAffichee() {
            return 'http://' + (this.form.portail_domaine || 'cyber.lan') + (this.port !== 80 ? ':' + this.port : '') + '/portail';
        },
        get fondEcran() {
            const f = this.form;
            return {
                fontFamily: f.police,
                background: f.fond_type === 'gradient'
                    ? 'radial-gradient(120% 90% at 50% 0, ' + f.fond_couleur_2 + ' 0, transparent 70%), ' + f.fond_couleur_1
                    : f.fond_couleur_1,
            };
        },
        get dirty() {
            return JSON.stringify(this.form) !== this.initial || this.logoNom !== '' || this.supprimerLogo;
        },

        init() {
            this.initial = JSON.stringify(this.form);
            this.$nextTick(() => {
                this.ajuster();
                if (window.ResizeObserver && this.$refs.scene) {
                    new ResizeObserver(() => this.ajuster()).observe(this.$refs.scene);
                }
            });
            this.$watch('mode', () => this.$nextTick(() => this.ajuster()));
            window.addEventListener('beforeunload', (e) => {
                if (this.dirty && !this.partant) { e.preventDefault(); e.returnValue = ''; }
            });
        },

        ajuster() {
            const s = this.$refs.scene;
            if (!s || !s.clientWidth) return;
            this.echelle = Math.min(1, s.clientWidth / this.cadre.w);
        },

        async scannerRouteur() {
            this.detectionEnCours = true;
            this.detectionMessage = 'Scan des cartes réseau en cours (lecture seule)...';
            this.detectionStatut = 'info';

            try {
                const portSaisi = Number(document.getElementById('mt-port')?.value || 8728) || 8728;
                const res = await window.cmFetch("{{ route('portail.admin.detecter') }}?port=" + encodeURIComponent(portSaisi));
                const data = await res.json();

                if (data.interfaces && data.interfaces.length > 0) {
                    this.interfaces = data.interfaces;
                }
                this.routeursDetectes = Array.isArray(data.routeurs) ? data.routeurs : [];

                const hostInput = document.getElementById('mt-host');
                if (hostInput && !hostInput.value.trim() && data.nb_ouverts === 1 && data.passerelle) {
                    hostInput.value = data.passerelle;
                }

                if (data.succes) {
                    this.detectionStatut = data.nb_ouverts > 1 ? 'avertissement' : 'succes';
                } else {
                    this.detectionStatut = data.nb_bloques > 0 ? 'avertissement' : 'erreur';
                }
                this.detectionMessage = data.message || 'Scan terminé.';
            } catch (e) {
                this.detectionStatut = 'erreur';
                this.detectionMessage = 'Erreur lors du scan réseau.';
            } finally {
                this.detectionEnCours = false;
            }
        },

        choisirRouteur(r) {
            const hostInput = document.getElementById('mt-host');
            const portInput = document.getElementById('mt-port');
            const userInput = document.getElementById('mt-user');

            if (hostInput && r?.ip) hostInput.value = r.ip;
            if (portInput && r?.port) portInput.value = r.port;
            if (userInput && !userInput.value.trim()) userInput.value = 'admin';

            this.verrouMessage = '';
            this.verrouConflit = false;
            window.dispatchEvent(new CustomEvent('cm-toast', {
                detail: { ok: true, message: 'Routeur ' + r.ip + ' sélectionné. Cliquez sur « Tester et verrouiller ce routeur ».' }
            }));
        },

        appliquerPasserelle(ipPasserelle) {
            const hostInput = document.getElementById('mt-host');
            if (hostInput && ipPasserelle) {
                hostInput.value = ipPasserelle;
            }
        },

        async testerEtVerrouiller(confirmerRemplacement = false) {
            const host = (document.getElementById('mt-host')?.value || '').trim();
            const port = (document.getElementById('mt-port')?.value || '8728').trim();
            const user = (document.getElementById('mt-user')?.value || 'admin').trim();
            const password = document.getElementById('mt-pass')?.value || '';
            const passwordVide = Boolean(document.getElementById('mt-pass-vide')?.checked);

            if (!host) {
                this.verrouStatut = 'erreur';
                this.verrouConflit = false;
                this.verrouMessage = "Renseignez ou sélectionnez d'abord l'adresse IP du boîtier MikroTik.";
                return;
            }

            this.verrouEnCours = true;
            this.verrouConflit = false;
            this.verrouMessage = '';

            try {
                const res = await window.cmFetch("{{ route('portail.admin.verrouiller') }}", {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        mikrotik_host: host,
                        mikrotik_port: Number(port) || 8728,
                        mikrotik_user: user || 'admin',
                        mikrotik_password: password,
                        mikrotik_password_vide: passwordVide,
                        confirmer_changement_routeur: Boolean(confirmerRemplacement),
                    }),
                });
                const data = await res.json();

                if (res.ok && data.ok) {
                    this.verrou = data.verrou || { actif: true };
                    if (data.conflit_serveur) this.conflitServeur = data.conflit_serveur;
                    this.verrouStatut = this.conflitServeur.conflit ? 'conflit' : 'succes';
                    this.verrouConflit = false;
                    this.verrouMessage = data.message;
                    if (document.getElementById('mt-pass')) document.getElementById('mt-pass').value = '';
                    window.dispatchEvent(new CustomEvent('cm-toast', { detail: { ok: !this.conflitServeur.conflit, message: data.message } }));
                } else if (res.status === 409 && data.conflit_identite) {
                    this.verrouStatut = 'conflit';
                    this.verrouConflit = true;
                    this.verrouMessage = data.message;
                } else {
                    this.verrouStatut = 'erreur';
                    this.verrouConflit = false;
                    this.verrouMessage = data.message || 'Échec de vérification du routeur.';
                }
            } catch (e) {
                this.verrouStatut = 'erreur';
                this.verrouConflit = false;
                this.verrouMessage = 'Erreur réseau lors de la vérification du routeur.';
            } finally {
                this.verrouEnCours = false;
            }
        },

        async prendreControleRouteur() {
            if (!confirm("Confirmez-vous que CE serveur devient le propriétaire officiel de ce routeur ?")) {
                return;
            }

            this.priseControleEnCours = true;
            this.priseControleMessage = '';

            try {
                const res = await window.cmFetch("{{ route('portail.admin.prendre-controle') }}", { method: 'POST' });
                const data = await res.json();

                if (data.conflit_serveur) this.conflitServeur = data.conflit_serveur;
                this.priseControleMessage = data.message || '';

                if (res.ok && data.ok) {
                    window.dispatchEvent(new CustomEvent('cm-toast', { detail: { ok: true, message: data.message } }));
                } else {
                    window.dispatchEvent(new CustomEvent('cm-toast', { detail: { ok: false, message: data.message || 'Échec.' } }));
                }
            } catch (e) {
                this.priseControleMessage = 'Erreur réseau lors de la prise de contrôle.';
            } finally {
                this.priseControleEnCours = false;
            }
        },

        async deverrouillerRouteur() {
            if (!confirm("Retirer le verrou matériel actuel ? Aucune synchronisation ne s'exécutera tant qu'un nouveau routeur n'aura pas été verrouillé.")) {
                return;
            }

            this.verrouEnCours = true;
            this.verrouConflit = false;
            try {
                const res = await window.cmFetch("{{ route('portail.admin.deverrouiller') }}", { method: 'POST' });
                const data = await res.json();
                if (res.ok && data.ok) {
                    this.verrou = data.verrou || { actif: false };
                    if (data.conflit_serveur) this.conflitServeur = data.conflit_serveur;
                    this.verrouStatut = 'succes';
                    this.verrouMessage = data.message;
                } else {
                    this.verrouStatut = 'erreur';
                    this.verrouMessage = data.message || 'Impossible de déverrouiller.';
                }
            } catch (e) {
                this.verrouStatut = 'erreur';
                this.verrouMessage = 'Erreur réseau lors du déverrouillage.';
            } finally {
                this.verrouEnCours = false;
            }
        },

        changerLogo(e) {
            const f = e.target.files[0];
            if (!f) return;
            if (f.size > 2 * 1024 * 1024) {
                this.logoErreur = 'Image trop lourde (2 Mo maximum).';
                e.target.value = '';
                return;
            }
            this.logoErreur = '';
            this.logoNom = f.name;
            this.logoUrl = URL.createObjectURL(f);
            this.supprimerLogo = false;
        },

        retirerLogo() {
            this.logoUrl = '';
            this.logoNom = '';
            this.logoErreur = '';
            this.supprimerLogo = true;
            if (this.$refs.logoInput) this.$refs.logoInput.value = '';
        },

        annuler() {
            this.form = JSON.parse(this.initial);
            this.logoUrl = this.logoInitial;
            this.logoNom = '';
            this.logoErreur = '';
            this.supprimerLogo = false;
            if (this.$refs.logoInput) this.$refs.logoInput.value = '';
        },
    }));
});
</script>

<form id="form-portail" method="POST" action="{{ route('portail.admin.save') }}" enctype="multipart/form-data" novalidate
      x-data="studioPortail(@js($payload))"
      @submit="partant = true; setTimeout(() => envoi = true, 0)"
      @pageshow.window="envoi = false"
      class="space-y-4">
    @csrf
    <input type="hidden" name="onglet" :value="tab">
    <input type="hidden" name="supprimer_logo" :value="supprimerLogo ? '1' : '0'">
    <input type="hidden" name="annonce_active" :value="form.annonce_active ? '1' : '0'">

    @include('portail.admin._entete')

    <x-flash />

    @if ($errors->any())
        <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-2.5 text-xs text-rose-800">
            <p class="font-semibold">Veuillez corriger les informations suivantes :</p>
            <ul class="mt-1 list-disc space-y-0.5 pl-5">
                @foreach ($errors->all() as $e)
                    <li>{{ $e }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($sync['ip_changee'])
        <div class="rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2 text-xs text-amber-900">
            <strong class="font-semibold">L'adresse IP de ce PC a changé :</strong>
            cliquez sur <strong>« Diffuser au routeur »</strong> pour mettre à jour la redirection.
        </div>
    @endif

    {{-- BARRE COMPACTE UNIQUE --}}
    <div class="sticky top-0 z-30 -mx-4 bg-slate-50/95 px-4 py-1.5 backdrop-blur-md border-b border-slate-200 sm:-mx-6 sm:px-6 dark:bg-slate-950/95 dark:border-slate-800">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <nav class="flex items-center space-x-2 sm:space-x-5" aria-label="Sous-onglets">
                @foreach ([['general', 'Général & Textes', 'pencil'], ['design', 'Design & Couleurs', 'palette'], ['reseau', 'Réseau & Routeur', 'wifi']] as [$id, $labelTexte, $ic])
                    <button type="button" role="tab" @click="tab = '{{ $id }}'"
                            :class="tab === '{{ $id }}'
                                ? 'border-violet-600 text-violet-700 font-bold dark:border-violet-400 dark:text-violet-300'
                                : 'border-transparent text-slate-500 hover:text-slate-800 hover:border-slate-300 dark:text-slate-400 dark:hover:text-slate-200'"
                            class="inline-flex items-center gap-1.5 border-b-2 py-2 px-1 text-xs transition focus:outline-none">
                        <x-icone :nom="$ic" class="h-3.5 w-3.5" />
                        <span>{{ $labelTexte }}</span>
                    </button>
                @endforeach
            </nav>

            <div class="flex items-center gap-2">
                <button type="submit" :disabled="envoi" class="{{ $bouton2 }}"
                        title="Enregistre dans Cyber Manager sans impacter le routeur.">
                    <x-icone nom="check" class="h-3.5 w-3.5 text-emerald-600" />
                    <span>Enregistrer</span>
                </button>

                <button type="submit" name="diffuser" value="1" :disabled="envoi"
                        class="inline-flex items-center justify-center gap-1.5 rounded-lg bg-violet-600 px-3 py-1.5 text-xs font-semibold text-white shadow-xs transition hover:bg-violet-700 focus:outline-none disabled:opacity-60"
                        title="Enregistre et applique directement la redirection sur le MikroTik.">
                    <x-icone nom="upload-cloud" class="h-3.5 w-3.5" />
                    <span x-text="envoi ? 'Envoi...' : 'Diffuser au routeur'">Diffuser au routeur</span>
                </button>
            </div>
        </div>
    </div>

    {{-- Formulaire et Aperçu --}}
    <div class="grid grid-cols-1 items-start gap-5 2xl:grid-cols-12 pt-1">
        <div class="min-w-0 space-y-5 2xl:col-span-7" x-ref="haut">
            @include('portail.admin._general')
            @include('portail.admin._design')
            @include('portail.admin._reseau')
        </div>

        <div class="min-w-0 2xl:sticky 2xl:top-14 2xl:col-span-5" x-ref="apercu">
            @include('portail.admin._apercu')
        </div>
    </div>

    <button type="button" @click="$refs.apercu.scrollIntoView({ behavior: 'smooth', block: 'start' })"
            class="fixed bottom-4 right-4 z-40 inline-flex items-center gap-1.5 rounded-full bg-violet-600 px-3.5 py-2 text-xs font-semibold text-white shadow-lg 2xl:hidden">
        <x-icone nom="eye" class="h-4 w-4" /> Aperçu
    </button>
</form>

<form id="form-reset" method="POST" action="{{ route('portail.admin.reset') }}">@csrf</form>
@endsection