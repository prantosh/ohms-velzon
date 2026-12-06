{{-- Specialisation picker shared by the staff booking screen and the public booking page.
     Expects $specialisations; clicking a button sets hidden #specialisation_id and triggers its change event. --}}
                        @php
                            // Keyword => [Remix icon, colour]. First match wins, so more specific keywords come first.
                            $specIconMap = [
                                'GYNAE'      => ['ri-women-line', 'danger'],
                                'PSYCH'      => ['ri-mental-health-line', 'info'],
                                'NEURO SURG' => ['ri-brain-line', 'danger'],
                                'NEURO'      => ['ri-brain-line', 'info'],
                                'CARDIO'     => ['ri-heart-pulse-line', 'danger'],
                                'ECHO'       => ['ri-heart-pulse-line', 'danger'],
                                'CHEST'      => ['ri-lungs-line', 'primary'],
                                'CHILD'      => ['ri-bear-smile-line', 'warning'],
                                'PAED'       => ['ri-bear-smile-line', 'warning'],
                                'DENTAL'     => ['ri-tooth-line', 'info'],
                                'DIABET'     => ['ri-drop-line', 'danger'],
                                'THYROID'    => ['ri-test-tube-line', 'success'],
                                'ENDOCRIN'   => ['ri-test-tube-line', 'success'],
                                'DIETIC'     => ['ri-apple-line', 'success'],
                                'ENT'        => ['ri-headphone-line', 'warning'],
                                'EYE'        => ['ri-eye-line', 'primary'],
                                'OPTOM'      => ['ri-glasses-line', 'primary'],
                                'GASTRO'     => ['ri-restaurant-line', 'warning'],
                                'NEPHRO'     => ['ri-contrast-drop-line', 'info'],
                                'URO'        => ['ri-contrast-drop-line', 'primary'],
                                'ORTHO'      => ['ri-walk-line', 'secondary'],
                                'RADIO'      => ['ri-body-scan-line', 'secondary'],
                                'USG'        => ['ri-scan-line', 'secondary'],
                                'RHEUMAT'    => ['ri-hand-heart-line', 'warning'],
                                'SKIN'       => ['ri-sun-line', 'warning'],
                                'DERMA'      => ['ri-sun-line', 'warning'],
                                'SURG'       => ['ri-surgical-mask-line', 'success'],
                                'MEDICINE'   => ['ri-capsule-line', 'primary'],
                                'GENERAL'    => ['ri-stethoscope-line', 'success'],
                            ];
                        @endphp

                        <div class="d-flex flex-wrap gap-2"
                             id="specialisationButtons">

                            @foreach($specialisations as $specialisation)

                                @php
                                    [$specIcon, $specColor] = ['ri-stethoscope-line', 'primary'];
                                    foreach ($specIconMap as $keyword => $style) {
                                        // Whole-word start match, so "ENT" doesn't match "GENERAL" etc.
                                        if (preg_match('/\b' . preg_quote($keyword, '/') . '/i', $specialisation->category)) {
                                            [$specIcon, $specColor] = $style;
                                            break;
                                        }
                                    }
                                @endphp

                                <button type="button"
                                        class="btn btn-light border spec-btn d-flex align-items-center gap-2 text-start"
                                        data-id="{{ $specialisation->id }}"
                                        title="{{ $specialisation->category }}">

                                    <span class="spec-icon flex-shrink-0">
                                        <span class="avatar-title rounded bg-{{ $specColor }}-subtle text-{{ $specColor }}">
                                            <i class="{{ $specIcon }}"></i>
                                        </span>
                                    </span>

                                    <span class="fw-medium">{{ $specialisation->category }}</span>

                                </button>

                            @endforeach

                        </div>
