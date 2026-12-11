<div x-show="tab === 'reseau'" x-cloak class="space-y-6" role="tabpanel">

    {{-- ALERTE CONFLIT DE PROPRIÉTAIRE MULTI-SERVEURS (Règle 2 & 4) --}}
    <div x-show="conflitServeur.conflit" x-cloak
         class="rounded-2xl border border-rose-300 bg-rose-50 p-4 text-xs text-rose-950 shadow-xs space-y-2.5 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-100">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="space-y-1">
                <p class="text-sm font-bold flex items-center gap-1.5">
                    <span>🛑</span>
                    <span>Un autre serveur Cyber Manager pilote actuellement ce routeur</span>
                </p>
                <p class="leading-relaxed">
                    Le routeur porte l'empreinte du serveur <strong class="font-mono" x-text="conflitServeur.autre_tag || 'inconnu'"></strong>
                    (ce PC est identifié <strong class="font-mono" x-text="conflitServeur.mon_tag"></strong>).
                    Par sécurité, toutes les écritures automatiques de ce PC sont suspendues pour éviter tout conflit entre serveurs.
                </p>
            </div>
            <button type="button" @click="prendreControleRouteur()" :disabled="priseControleEnCours"
                    class="shrink-0 rounded-lg bg-rose-600 px-3 py-2 text-xs font-bold text-white shadow-xs hover:bg-rose-700 disabled:opacity-50">
                <span x-text="priseControleEnCours ? 'Prise de contrôle…' : 'Prendre le contrôle depuis ce serveur'"></span>
            </button>
        </div>
        <p x-show="priseControleMessage" x-cloak class="font-semibold" x-text="priseControleMessage"></p>
    </div>

    {{-- CARTE 1 : ASSISTANT DE LIAISON NON DESTRUCTIF + ACCÈS ROUTEUR --}}
    <x-portail.carte titre="Liaison avec le routeur MikroTik" aide="Permet à Cyber Manager de piloter le Wi-Fi, couper les connexions expirées et rediriger les clients." icone="key">
        <div class="space-y-4">

            {{-- Assistant de détection non destructif (Zéro Terminal) --}}
            <div class="rounded-xl border border-violet-200 bg-violet-50/80 p-4 text-xs text-slate-800 space-y-3 dark:border-violet-900/50 dark:bg-violet-950/30 dark:text-violet-200">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="font-bold text-violet-950 dark:text-violet-100 text-sm flex items-center gap-1.5">
                        <x-icone nom="wifi" class="h-4 w-4 text-violet-600" />
                        Assistant de détection (lecture seule)
                    </p>
                    <button type="button" @click="scannerRouteur()" :disabled="detectionEnCours"
                            class="inline-flex items-center gap-1.5 rounded-lg bg-violet-600 px-3 py-1.5 font-bold text-white shadow hover:bg-violet-700 disabled:opacity-50">
                        <span x-bind:class="detectionEnCours ? 'animate-spin inline-block' : 'inline-block'">
                            <x-icone nom="refresh" class="h-3.5 w-3.5" />
                        </span>
                        <span x-text="detectionEnCours ? 'Scan en cours...' : '🔍 Détecter les routeurs'"></span>
                    </button>
                </div>

                <p class="leading-relaxed">
                    Analyse toutes vos cartes réseau actives sans rien modifier ni enregistrer automatiquement. Vous choisissez ensuite le bon boîtier.
                </p>

                <div x-show="detectionMessage" x-cloak
                     :class="{
                        'border-emerald-300 bg-emerald-50 text-emerald-800': detectionStatut === 'succes',
                        'border-amber-300 bg-amber-50 text-amber-800': detectionStatut === 'avertissement',
                        'border-rose-300 bg-rose-50 text-rose-800': detectionStatut === 'erreur',
                        'border-violet-200 bg-white text-slate-700': detectionStatut === 'info'
                     }"
                     class="rounded-lg border p-2.5 font-medium transition">
                    <span x-text="detectionMessage"></span>
                </div>

                {{-- Liste des routeurs / passerelles détectés --}}
                <template x-if="routeursDetectes.length > 0">
                    <div class="space-y-2 pt-2 border-t border-violet-200/60 dark:border-violet-900/40">
                        <p class="font-semibold text-slate-800 dark:text-slate-200">Équipements détectés sur vos réseaux :</p>

                        <div class="space-y-2">
                            <template x-for="(r, idx) in routeursDetectes" :key="r.ip + '-' + idx">
                                <div class="rounded-lg border bg-white p-3 shadow-2xs dark:bg-slate-900"
                                     :class="{
                                        'border-emerald-300': r.statut === 'api_ouvert',
                                        'border-amber-300': r.statut === 'hotspot_bloque',
                                        'border-slate-200 dark:border-slate-800': r.statut !== 'api_ouvert' && r.statut !== 'hotspot_bloque'
                                     }">
                                    <div class="flex flex-wrap items-start justify-between gap-2">
                                        <div class="space-y-1 min-w-0">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="font-mono text-sm font-bold text-slate-900 dark:text-white" x-text="r.ip"></span>

                                                <span class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                                                      :class="{
                                                        'bg-emerald-100 text-emerald-800': r.statut === 'api_ouvert',
                                                        'bg-amber-100 text-amber-900': r.statut === 'hotspot_bloque',
                                                        'bg-rose-100 text-rose-800': r.statut === 'api_ferme',
                                                        'bg-slate-100 text-slate-600': r.statut === 'injoignable'
                                                      }"
                                                      x-text="r.libelle"></span>

                                                <span x-show="r.est_actuel" class="rounded-full bg-violet-100 px-2 py-0.5 text-[10px] font-bold text-violet-800">
                                                    Configuré actuellement
                                                </span>
                                            </div>

                                            <p class="text-[11px] text-slate-600 dark:text-slate-400" x-text="r.message"></p>

                                            <div class="flex flex-wrap gap-x-4 gap-y-1 text-[11px] text-slate-500 font-mono">
                                                <span x-show="r.carte" x-text="'Carte : ' + r.carte"></span>
                                                <span x-show="r.ip_locale" x-text="'IP ce PC : ' + r.ip_locale"></span>
                                                <span x-show="r.mac_locale" x-text="'MAC ce PC : ' + r.mac_locale"></span>
                                            </div>
                                        </div>

                                        <div class="flex flex-wrap items-center gap-1.5 shrink-0">
                                            <button type="button"
                                                    x-show="r.statut === 'api_ouvert'"
                                                    @click="choisirRouteur(r)"
                                                    class="rounded-lg bg-violet-600 px-2.5 py-1.5 text-[11px] font-bold text-white hover:bg-violet-700">
                                                Choisir ce routeur
                                            </button>

                                            <button type="button"
                                                    x-show="r.statut !== 'api_ouvert' && r.statut !== 'injoignable'"
                                                    @click="choisirRouteur(r)"
                                                    class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-[11px] font-semibold text-slate-700 hover:bg-slate-50">
                                                Sélectionner quand même
                                            </button>

                                            <button type="button"
                                                    x-show="r.statut === 'hotspot_bloque' && r.mac_locale"
                                                    @click="cmCopy(r.mac_locale)"
                                                    class="rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-1.5 text-[11px] font-bold text-amber-900 hover:bg-amber-100">
                                                Copier la MAC
                                            </button>
                                        </div>
                                    </div>

                                    {{-- Aide claire si le HotSpot du routeur bloque ce serveur --}}
                                    <div x-show="r.statut === 'hotspot_bloque'" x-cloak
                                         class="mt-2 rounded-lg border border-amber-200 bg-amber-50/70 p-2 text-[11px] text-amber-950 space-y-1">
                                        <p class="font-bold">Pourquoi l'API est bloquée ?</p>
                                        <p>
                                            Ce serveur (<span class="font-mono font-bold" x-text="r.mac_locale || 'MAC inconnue'"></span>) est connecté derrière le HotSpot sans être autorisé.
                                            Pour autoriser le tout premier contact :
                                        </p>
                                        <p>• <strong>Option A :</strong> dans Winbox (<span class="font-mono">IP → Hotspot → IP Bindings → +</span>), ajoutez la MAC <span class="font-mono font-bold" x-text="r.mac_locale || 'de ce PC'"></span> en <span class="font-mono">type: bypassed</span>.</p>
                                        <p>• <strong>Option B :</strong> ouvrez une session Wi-Fi/portail une fois sur ce PC (ou branchez ce PC sur un port hors HotSpot) : dès le 1er accès API, Cyber Manager enregistrera lui-même ce bypass définitivement.</p>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>

                {{-- Liste dynamique des cartes physiques détectées --}}
                <template x-if="interfaces.length > 0">
                    <div class="mt-2 space-y-1.5 pt-2 border-t border-violet-200/60 dark:border-violet-900/40">
                        <p class="font-semibold text-slate-700 dark:text-slate-300">Cartes réseau détectées sur ce PC :</p>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            <template x-for="(c, idx) in interfaces" :key="idx">
                                <div class="flex items-center justify-between rounded-lg bg-white p-2 border border-slate-200 shadow-2xs text-[11px] dark:bg-slate-900 dark:border-slate-800">
                                    <div class="min-w-0 pr-2">
                                        <div class="font-bold truncate text-slate-800 dark:text-slate-200" x-text="c.nom"></div>
                                        <div class="text-slate-500 font-mono" x-text="'IP : ' + c.ip"></div>
                                        <div class="text-slate-500 font-mono" x-show="c.mac" x-text="'MAC : ' + c.mac"></div>
                                        <div class="text-slate-500 font-mono" x-text="c.passerelle ? ('Passerelle : ' + c.passerelle) : 'Sans passerelle'"></div>
                                    </div>
                                    <template x-if="c.passerelle">
                                        <button type="button" @click="appliquerPasserelle(c.passerelle)"
                                                class="shrink-0 rounded bg-violet-100 hover:bg-violet-200 text-violet-800 px-2 py-1 font-bold">
                                            Choisir
                                        </button>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>
            </div>

            <label class="flex items-center gap-2 text-xs text-slate-600 dark:text-slate-400">
                <input type="checkbox" name="efface_routeur" value="1" class="rounded border-slate-300 text-violet-600 focus:ring-violet-500">
                <span>Désactiver le routeur (mode autonome pour postes clients sans Wi-Fi).</span>
            </label>

            {{-- Champs de formulaire --}}
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div class="sm:col-span-2">
                    <label for="mt-host" class="{{ $label }}">Adresse IP du boîtier MikroTik</label>
                    <input id="mt-host" type="text" name="mikrotik_host"
                           value="{{ old('mikrotik_host', $routeurConfig['host']) }}"
                           placeholder="Ex : 192.168.88.1 ou 128.0.1.1" inputmode="decimal" autocomplete="off" class="{{ $champ }} font-mono">
                    <p class="mt-1 text-[11px] text-slate-500">Choisissez un équipement détecté ci-dessus ou saisissez son IP.</p>
                </div>
                <div>
                    <label for="mt-port" class="{{ $label }}">Port API RouterOS</label>
                    <input id="mt-port" type="number" name="mikrotik_port"
                           value="{{ old('mikrotik_port', $routeurConfig['port'] ?: 8728) }}"
                           min="1" max="65535" class="{{ $champ }} font-mono">
                    <p class="mt-1 text-[11px] text-slate-500">Port par défaut : 8728</p>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div>
                    <label for="mt-user" class="{{ $label }}">Nom d'utilisateur Winbox</label>
                    <input id="mt-user" type="text" name="mikrotik_user"
                           value="{{ old('mikrotik_user', $routeurConfig['user'] ?: 'admin') }}" autocomplete="off" class="{{ $champ }}">
                    <p class="mt-1 text-[11px] text-slate-500">Par défaut sur un matériel neuf : admin</p>
                </div>
                <div>
                    <label for="mt-pass" class="{{ $label }}">Mot de passe Winbox</label>
                    <input id="mt-pass" type="password" name="mikrotik_password" autocomplete="new-password"
                           placeholder="{{ $routeurConfig['mot_de_passe_defini'] ? 'Mot de passe configuré (laisser vide pour conserver)' : 'Laisser vide si aucun mot de passe' }}"
                           class="{{ $champ }}">
                    <p class="mt-1 text-[11px] text-slate-500">Le mot de passe de votre routeur (neuf : vide)</p>
                    <label class="mt-1.5 flex items-center gap-2 text-[11px] text-slate-600 dark:text-slate-400 cursor-pointer">
                        <input id="mt-pass-vide" type="checkbox" name="mikrotik_password_vide" value="1"
                               class="rounded border-slate-300 text-violet-600 focus:ring-violet-500">
                        <span>Ce routeur n'a aucun mot de passe (effacer l'ancien mot de passe)</span>
                    </label>
                </div>
            </div>

            {{-- VERROU D'IDENTITÉ MATÉRIEL + AUTO-BYPASS + PROPRIÉTAIRE (Règle 2 & 4) --}}
            <div class="rounded-xl border p-4 text-xs space-y-3 transition"
                 :class="verrou.actif
                    ? 'border-emerald-200 bg-emerald-50/70 text-slate-800 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-slate-200'
                    : 'border-amber-200 bg-amber-50/80 text-slate-800 dark:border-amber-900/50 dark:bg-amber-950/30 dark:text-slate-200'">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <p class="font-bold text-sm flex items-center gap-1.5">
                            <span x-text="verrou.actif ? '🔒' : '⚠'"></span>
                            <span x-text="verrou.actif ? 'Routeur verrouillé par empreinte matérielle' : 'Identité matérielle non encore verrouillée'"></span>
                        </p>
                        <p class="mt-0.5 text-[11px] opacity-85">
                            Identifiant de ce serveur : <strong class="font-mono" x-text="conflitServeur.mon_tag"></strong>
                            <span x-show="verrou.actif && !conflitServeur.conflit"> · propriétaire actif.</span>
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button type="button" @click="testerEtVerrouiller(false)" :disabled="verrouEnCours"
                                class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 font-bold text-white shadow-xs hover:bg-slate-800 disabled:opacity-50 dark:bg-violet-600 dark:hover:bg-violet-700">
                            <span x-text="verrouEnCours ? 'Vérification…' : (verrou.actif ? 'Re-vérifier et maintenir le bypass' : 'Tester et verrouiller ce routeur')"></span>
                        </button>

                        <button type="button" x-show="verrou.actif" x-cloak @click="deverrouillerRouteur()" :disabled="verrouEnCours"
                                class="inline-flex items-center gap-1 rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 font-semibold text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200">
                            Changer de routeur
                        </button>
                    </div>
                </div>

                {{-- Détails du matériel verrouillé --}}
                <template x-if="verrou.actif">
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-2 border-t border-emerald-200/70 dark:border-emerald-900/40 text-[11px]">
                        <div>
                            <span class="block text-slate-500">Identité</span>
                            <strong class="font-mono" x-text="verrou.identity || '—'"></strong>
                        </div>
                        <div>
                            <span class="block text-slate-500">Modèle</span>
                            <strong class="font-mono" x-text="verrou.model || '—'"></strong>
                        </div>
                        <div>
                            <span class="block text-slate-500">N° Série</span>
                            <strong class="font-mono" x-text="verrou.serial || '—'"></strong>
                        </div>
                        <div>
                            <span class="block text-slate-500">Software ID</span>
                            <strong class="font-mono" x-text="verrou.software_id || '—'"></strong>
                        </div>
                    </div>
                </template>

                {{-- Retour du test / bypass / conflit d'identité --}}
                <div x-show="verrouMessage" x-cloak
                     :class="{
                        'border-emerald-300 bg-white text-emerald-800': verrouStatut === 'succes',
                        'border-rose-300 bg-rose-50 text-rose-800': verrouStatut === 'erreur',
                        'border-amber-300 bg-amber-50 text-amber-900': verrouStatut === 'conflit'
                     }"
                     class="rounded-lg border p-2.5 space-y-2 font-medium">
                    <p x-text="verrouMessage"></p>
                    <template x-if="verrouConflit">
                        <button type="button" @click="testerEtVerrouiller(true)" :disabled="verrouEnCours"
                                class="inline-flex items-center gap-1.5 rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-rose-700">
                            Remplacer le verrou par ce nouveau boîtier
                        </button>
                    </template>
                </div>
            </div>
        </div>
    </x-portail.carte>

    {{-- ÉTAT RÉEL DE LA DERNIÈRE DIFFUSION AU ROUTEUR --}}
    <section class="rounded-2xl border p-4 text-xs {{ $sync['jamais'] ? 'border-slate-200 bg-white' : ($sync['ok'] ? 'border-emerald-200 bg-emerald-50/60' : 'border-rose-200 bg-rose-50') }} dark:bg-slate-900">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="font-bold text-sm text-slate-900 dark:text-white">Dernière diffusion au routeur</p>
            @if ($sync['jamais'])
                <span class="text-slate-500">Jamais effectuée</span>
            @else
                <span class="font-semibold {{ $sync['ok'] ? 'text-emerald-700' : 'text-rose-700' }}">
                    {{ $sync['ok'] ? '✔ Réussie' : '✖ Échouée' }} · {{ $sync['il_y_a'] }}
                </span>
            @endif
        </div>

        @unless ($sync['jamais'])
            <p class="mt-1 text-slate-700 dark:text-slate-300">{{ $sync['message'] }}</p>

            @if (!empty($sync['etapes']))
                <ul class="mt-2 space-y-1">
                    @foreach ($sync['etapes'] as $e)
                        <li class="flex gap-2">
                            <span class="{{ $e['ok'] ? 'text-emerald-600' : (!empty($e['critique']) ? 'text-rose-600' : 'text-amber-600') }}">
                                {{ $e['ok'] ? '✔' : (!empty($e['critique']) ? '✖' : '⚠') }}
                            </span>
                            <span><strong>{{ $e['nom'] }}</strong> — <span class="text-slate-600 dark:text-slate-400">{{ $e['detail'] }}</span></span>
                        </li>
                    @endforeach
                </ul>
            @endif
        @endunless
    </section>

    {{-- CARTE 2 : NOM D'ACCÈS DU CYBER --}}
    <x-portail.carte titre="Nom d'accès local du Cybercafé" aide="Nom mémorisable sans chiffre utilisé par le personnel pour ouvrir l'interface et par les téléphones pour le Wi-Fi." icone="globe">
        <div class="space-y-4">
            <div>
                <label for="f-domaine" class="{{ $label }}">Nom d'accès local du serveur (ex : cyber.lan)</label>
                <div class="flex">
                    <span class="inline-flex items-center rounded-l-lg border border-r-0 border-slate-300 bg-slate-50 px-3 text-sm text-slate-500">http://</span>
                    <input id="f-domaine" type="text" name="portail_domaine" x-model="form.portail_domaine" maxlength="100"
                           placeholder="cyber.lan"
                           autocomplete="off" autocapitalize="off" spellcheck="false" class="{{ $champ }} rounded-l-none font-mono">
                </div>
                <div class="mt-2 text-xs text-slate-500 space-y-1">
                    <p>• <strong>Pour vos personnels (PC de caisse) :</strong> ils tapent simplement ce nom dans leur navigateur pour se connecter à Cyber Manager.</p>
                    <p>• <strong>Pour les smartphones Wi-Fi :</strong> ils sont automatiquement dirigés vers <code>nom/portail</code> pour entrer leur ticket.</p>
                </div>
            </div>

            <div>
                <span class="{{ $label }}">Adresse IP actuelle de ce serveur</span>
                <input type="text" readonly value="{{ $ipServeur ?? 'Non détectée' }}"
                       class="w-full rounded-lg border-slate-200 bg-slate-50 font-mono text-sm {{ $ipServeur ? 'text-slate-800' : 'text-rose-600' }}">
                <details class="mt-2 text-xs text-slate-600 dark:text-slate-400" @if ($errors->has('portail_ip_serveur') || $ipManuelle) open @endif>
                    <summary class="cursor-pointer font-semibold text-violet-700 hover:underline">Forcer une adresse IP manuellement si besoin</summary>
                    <div class="mt-2">
                        <input type="text" name="portail_ip_serveur" value="{{ old('portail_ip_serveur', $ipManuelle) }}" inputmode="decimal"
                               placeholder="Laisser vide pour la détection automatique" autocomplete="off" class="{{ $champ }} font-mono">
                        <p class="mt-1">Renseignez ce champ uniquement si vous souhaitez imposer une IP fixe au lieu de la détection automatique.</p>
                    </div>
                </details>
            </div>

            @if ($urlIp)
                <div>
                    <span class="{{ $label }}">Lien direct de secours</span>
                    <div class="flex gap-2">
                        <input type="text" readonly value="{{ $urlIp }}" class="w-full rounded-lg border-slate-200 bg-slate-50 font-mono text-xs text-slate-700">
                        <button type="button" @click="cmCopy(@js($urlIp))" class="{{ $bouton2 }} shrink-0 !px-3">
                            <x-icone nom="copy" class="h-4 w-4" /> Copier
                        </button>
                    </div>
                </div>
            @endif
        </div>
    </x-portail.carte>

    {{-- CARTE 3 : DÉPANNAGE ET RÉINITIALISATION ROUTEUR --}}
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6 dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-base font-bold text-slate-900 dark:text-white">Le portail ne s'affiche pas sur certains téléphones ?</h2>
        <p class="mt-1 text-xs text-slate-600 dark:text-slate-400 leading-relaxed">
            Ce bouton recalcule l'adresse IP du PC, nettoie les règles obsolètes du routeur, autorise l'accès préalable (Walled Garden)
            et redémarre le service HotSpot du boîtier.
        </p>
        <button type="submit" formaction="{{ route('portail.admin.configurer') }}" :disabled="envoi"
                @click="if (! confirm('Synchroniser et redémarrer le HotSpot MikroTik ? Les clients connectés seront temporairement rafraîchis.')) $event.preventDefault()"
                class="mt-3 inline-flex items-center justify-center gap-2 rounded-xl bg-slate-900 px-4 py-2.5 text-xs font-semibold text-white shadow-sm transition hover:bg-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-900 disabled:cursor-wait disabled:opacity-60">
            <x-icone nom="refresh" class="h-4 w-4" /> Réinitialiser et redémarrer le HotSpot
        </button>
    </section>
</div>