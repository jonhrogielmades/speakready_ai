@extends('mobile.layouts.app')
@section('title', 'AI Coach')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/mobile/user/coach.css?v=2') }}" data-page-style="user-coach">
<link rel="stylesheet" href="{{ asset('css/mobile/user/coach-2.css?v=31') }}" data-page-style="user-coach-2">
@endpush

@section('content')
@php
    $coachUser = Auth::user();
    $coachUserInitial = $coachUser ? strtoupper(substr((string) $coachUser->name, 0, 1)) : 'U';
    $coachUserPhotoUrl = $coachUser?->profile_photo_url;
    $coachAllowedExtensions = \App\Support\SystemSettings::allowedUploadExtensions();
    $coachAllowedAccept = collect($coachAllowedExtensions)->map(fn ($extension) => '.'.$extension)->implode(',');
    $coachMaxFileBytes = \App\Support\SystemSettings::uploadMaxKilobytes() * 1024;
@endphp
@include('mobile.partials.page-hero-styles')

<div class="db-section active" id="ai-coach-page" data-chat-url="{{ route('user.coach.chat') }}" data-transcribe-url="{{ route('user.coach.transcribe') }}" data-conversation-url="{{ url('/coach/conversation') }}" data-clear-url="{{ route('user.coach.clear') }}" style="height:100%">
    <div class="sr-page-hero coach-progress-hero" id="coachHero">
        <div class="sr-page-hero-inner">
            <div class="sr-page-hero-copy">
                <div class="coach-hero-icon"><i class="fa-solid fa-headset"></i></div>
                <div>
                    <h4 class="sr-page-hero-title text-gradient-primary">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3a7 7 0 0 0-7 7v3a4 4 0 0 0 4 4h1v-6H7v-1a5 5 0 0 1 10 0v1h-3v6h1a4 4 0 0 0 4-4v-3a7 7 0 0 0-7-7Z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M9 21h6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                        AI Coach
                    </h4>
                    <p class="sr-page-hero-subtitle">Ask for advice, resume feedback, and focused practice guidance.</p>
                </div>
            </div>
        </div>
        <svg class="sr-page-hero-art" viewBox="0 0 220 150" aria-hidden="true">
            <defs><linearGradient id="coachPanel" x1="36" y1="18" x2="176" y2="128"><stop stop-color="#DBEAFE"/><stop offset="1" stop-color="#ECFEFF"/></linearGradient><linearGradient id="coachBlue" x1="62" y1="38" x2="164" y2="116"><stop stop-color="#3B82F6"/><stop offset="1" stop-color="#06B6D4"/></linearGradient></defs>
            <rect x="34" y="22" width="152" height="106" rx="18" fill="url(#coachPanel)" stroke="#BFDBFE" stroke-width="3"/><rect x="64" y="53" width="92" height="56" rx="20" fill="url(#coachBlue)"/><circle cx="92" cy="79" r="7" fill="#EFF6FF"/><circle cx="128" cy="79" r="7" fill="#EFF6FF"/><path d="M92 96h36" stroke="#EFF6FF" stroke-width="6" stroke-linecap="round"/><path d="M110 53V38" stroke="#2563EB" stroke-width="6" stroke-linecap="round"/><circle cx="110" cy="34" r="8" fill="#22C55E"/><path d="M156 70h22v24h-13l-9 9V70Z" fill="#BAE6FD"/><path d="M30 134c34-11 72-11 108 0s58 8 78-3" fill="none" stroke="#93C5FD" stroke-width="5" stroke-linecap="round" opacity=".5"/>
        </svg>
    </div>
    <div class="chat-container animate-fade-up">
        
        <!-- Sidebar History -->
        <div class="chat-sidebar d-none d-md-flex" id="coach-sidebar">
            <div style="padding:20px; border-bottom:1px solid var(--bd);">
                <button type="button" class="btn btn-outline-primary w-100" style="border-radius:12px;font-weight:600" onclick="newConversation()">
                    <i class="fa-solid fa-plus me-2"></i> New Conversation
                </button>
            </div>
            <div style="overflow-y:auto; flex-grow:1" id="conversationsList">
                <div style="padding:16px 16px 8px; font-size:.75rem; font-weight:700; color:var(--tx3); text-transform:uppercase; letter-spacing:1px">Recent</div>
                @forelse($recentConversations as $conv)
                    <div class="history-item" id="conv-{{ $conv->id }}">
                        <div class="d-flex align-items-center flex-grow-1" onclick="loadConversation({{ $conv->id }})">
                            <i class="fa-regular fa-message"></i> 
                            <span class="text-truncate" style="max-width: 150px;">{{ $conv->title ?: 'New Conversation' }}</span>
                        </div>
                        <button type="button" class="btn btn-link text-danger p-0 ms-2" onclick="deleteConversation({{ $conv->id }})">
                            <i class="fa-solid fa-trash-can" style="margin:0;"></i>
                        </button>
                    </div>
                @empty
                    <div style="padding:0 16px; font-size:.8rem; color:var(--tx3);">No recent conversations</div>
                @endforelse
                
                <div style="padding:16px 16px 8px; font-size:.75rem; font-weight:700; color:var(--tx3); text-transform:uppercase; letter-spacing:1px; margin-top: 10px;">Older</div>
                @forelse($olderConversations as $conv)
                    <div class="history-item" id="conv-{{ $conv->id }}">
                        <div class="d-flex align-items-center flex-grow-1" onclick="loadConversation({{ $conv->id }})">
                            <i class="fa-regular fa-message"></i> 
                            <span class="text-truncate" style="max-width: 150px;">{{ $conv->title ?: 'New Conversation' }}</span>
                        </div>
                        <button type="button" class="btn btn-link text-danger p-0 ms-2" onclick="deleteConversation({{ $conv->id }})">
                            <i class="fa-solid fa-trash-can" style="margin:0;"></i>
                        </button>
                    </div>
                @empty
                    <div style="padding:0 16px; font-size:.8rem; color:var(--tx3);">No older conversations</div>
                @endforelse
            </div>
        </div>

        <!-- Main Chat Area -->
        <div class="chat-main">
            <!-- Header -->
            <div class="coach-chat-header">
                <div class="d-flex align-items-center">
                    <div>
                        <div class="coach-disclaimer">
                            <i class="fa-regular fa-circle-info" aria-hidden="true"></i>
                            AI can be wrong. Check advice and share only true facts.
                        </div>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <div class="coach-actions" id="coachActions">
                        <button class="coach-actions-toggle" id="coachActionsToggle" type="button" aria-label="Open conversation actions" aria-expanded="false" aria-controls="coachActionsMenu" onclick="toggleCoachActions(event)">
                            <i class="fa-solid fa-ellipsis-vertical"></i>
                        </button>
                        <div class="coach-actions-menu" id="coachActionsMenu" role="menu" aria-labelledby="coachActionsToggle">
                            <button class="coach-actions-item" type="button" role="menuitem" onclick="newConversation(); closeCoachActions();">
                                <i class="fa-solid fa-plus"></i>
                                <span>New conversation</span>
                            </button>
                            <div class="coach-actions-divider"></div>
                            <div class="coach-actions-heading">Recent history</div>
                            @forelse($recentConversations as $conv)
                                <button class="coach-actions-history" type="button" role="menuitem" data-conversation-id="{{ $conv->id }}" onclick="loadConversation({{ $conv->id }}); closeCoachActions();">
                                    <i class="fa-regular fa-message"></i>
                                    <span>{{ $conv->title ?: 'New Conversation' }}</span>
                                </button>
                            @empty
                                <div class="coach-actions-empty">No recent conversations</div>
                            @endforelse
                            <div class="coach-actions-heading">Older history</div>
                            @forelse($olderConversations as $conv)
                                <button class="coach-actions-history" type="button" role="menuitem" data-conversation-id="{{ $conv->id }}" onclick="loadConversation({{ $conv->id }}); closeCoachActions();">
                                    <i class="fa-regular fa-clock"></i>
                                    <span>{{ $conv->title ?: 'New Conversation' }}</span>
                                </button>
                            @empty
                                <div class="coach-actions-empty">No older conversations</div>
                            @endforelse
                            <div class="coach-actions-divider"></div>
                            <button class="coach-actions-item danger" type="button" role="menuitem" onclick="deleteCurrentConversation();">
                                <i class="fa-solid fa-trash-can"></i>
                                <span>Delete convo</span>
                            </button>
                            <button class="coach-actions-item danger" type="button" role="menuitem" onclick="clearCoachHistory();">
                                <i class="fa-solid fa-broom"></i>
                                <span>Clear all history</span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Messages -->
            <div class="chat-messages" id="chatBox">
                <div class="text-center" style="margin-bottom:16px" id="chatDateBadge">
                    <span class="db-badge" style="background:rgba(255,255,255,0.05);color:var(--tx3)">Today</span>
                </div>

                <div class="coach-msg-row" id="welcomeMsg">
                    <div class="coach-avatar">
                        <i class="fa-solid fa-robot"></i>
                    </div>
                    <div class="chat-bubble bubble-ai">
                        Hello {{ Auth::user()->name }}! I can use your <span class="coach-important">competency map</span> and <span class="coach-important">verified story index</span> to explain scores, rehearse <span class="coach-important">truthful answers</span>, and prepare your next <span class="coach-important">job-specific practice step</span>. I will <span class="coach-important">never invent experience</span> for you.
                    </div>
                </div>
                
                <div id="typingIndicator" class="d-none coach-msg-row">
                     <div class="coach-avatar">
                        <i class="fa-solid fa-robot"></i>
                    </div>
                    <div class="chat-bubble bubble-ai" style="padding:12px 20px;display:flex;align-items:center;gap:4px">
                        <div style="width:8px;height:8px;background:rgba(255,255,255,0.5);border-radius:50%;animation:pulse 1.5s infinite"></div>
                        <div style="width:8px;height:8px;background:rgba(255,255,255,0.5);border-radius:50%;animation:pulse 1.5s infinite .2s"></div>
                        <div style="width:8px;height:8px;background:rgba(255,255,255,0.5);border-radius:50%;animation:pulse 1.5s infinite .4s"></div>
                    </div>
                </div>
            </div>

            <!-- Input Area -->
            <div class="chat-input-area" id="coach-input-area">
                <div class="chat-attachment-preview" id="chatAttachmentPreview" aria-live="polite"></div>
                <div class="coach-voice-transcript-panel" id="coachVoiceTranscriptPanel" hidden>
                    <div class="coach-voice-transcript-head">
                        <span><i class="fa-solid fa-wave-square" aria-hidden="true"></i> Transcription</span>
                        <span id="coachVoiceTranscriptStatus" data-type="info">Ready</span>
                    </div>
                    <textarea class="coach-voice-transcript-text" id="coachVoiceTranscript" rows="3" placeholder="Voice transcription will appear here..." oninput="handleCoachTranscriptInput(this)"></textarea>
                </div>
                @include('shared.user.coach-suggested-prompts')
                <div class="chat-input-wrapper">
                    <input class="chat-file-input" id="coachFiles" type="file" multiple accept="{{ $coachAllowedAccept }}">
                    <button class="chat-attachment-btn" type="button" id="coachAttachBtn" aria-label="Add attachment" title="Add resume, certificate, PDF, DOCX, or image" onclick="document.getElementById('coachFiles').click()">
                        <i class="fa-solid fa-plus"></i>
                    </button>
                    <textarea class="chat-textarea" id="chatMsg" rows="1" placeholder="Ask your AI coach..." oninput="handleCoachMessageInput(this)"></textarea>
                    <div class="coach-voice-wave" id="coachVoiceWave" aria-hidden="true">
                        <span></span><span></span><span></span><span></span><span></span>
                    </div>
                    <button class="chat-voice-btn" type="button" id="coachVoiceBtn" aria-label="Start voice prompt" aria-pressed="false" title="Speak a message" onclick="toggleCoachVoicePrompt()">
                        <i class="fa-solid fa-microphone"></i>
                    </button>
                    <button class="chat-send-btn" type="button" id="chatSendBtn" aria-label="Send message" title="Send message" onclick="sendMsg()"><i class="fa-solid fa-arrow-up"></i></button>
                </div>
                <div class="coach-inline-feedback" id="coachInlineFeedback" role="status" aria-live="polite"></div>
            </div>
        </div>
    </div>

    <script>
        let coachChatHistory = [];
        let currentConversationId = null;
        let coachViewToken = 0;
        let coachLoadingConversation = false;
        let coachReviewAnswerIdHandoff = null;
        let coachReviewPromptHandoffPending = false;
        let coachSelectedFiles = [];
        let coachSending = false;
        let coachVoiceRecognition = null;
        let coachVoiceActive = false;
        let coachVoiceStarting = false;
        let coachVoiceBaseText = '';
        let coachVoiceFinalText = '';
        let coachVoiceInterimText = '';
        let coachVoiceStopRequested = false;
        let coachVoiceMediaStream = null;
        let coachVoiceMediaRecorder = null;
        let coachVoiceRecordedChunks = [];
        let coachVoiceRecordingMimeType = '';
        let coachVoiceServerTranscribing = false;
        let coachVoiceTranscriptEditedAt = 0;
        let coachVoiceStopEditBaseline = 0;
        const CoachSpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
        const coachVoiceServerMimeTypes = [
            'audio/webm;codecs=opus',
            'audio/webm',
            'audio/mp4',
            'audio/ogg;codecs=opus',
            'audio/ogg',
            'audio/wav'
        ];
        const coachAllowedExtensions = @json($coachAllowedExtensions);
        const coachMaxFiles = 3;
        const coachMaxFileBytes = @json($coachMaxFileBytes);
        const coachUserPhotoUrl = @json($coachUserPhotoUrl);
        const coachUserInitial = @json($coachUserInitial);
        const coachEmptyRecentText = 'No recent conversations';
        const coachEmptyOlderText = 'No older conversations';

        function setCoachTitle(title) {
            const titleEl = document.getElementById('coachChatTitle');
            if (titleEl) {
                titleEl.textContent = title || 'New conversation';
            }
        }

        function showCoachFeedback(message, type = 'info') {
            const feedback = document.getElementById('coachInlineFeedback');
            if (!feedback) return;

            feedback.textContent = message || '';
            feedback.dataset.type = type;
            feedback.classList.toggle('show', Boolean(message));
        }

        function coachCsrfToken() {
            return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());
        }

        function coachFetch(url, options = {}) {
            return fetch(url, {
                ...options,
                credentials: options.credentials || 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': coachCsrfToken(),
                    ...(options.headers || {})
                }
            });
        }

        async function coachJson(response, fallbackMessage) {
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(data.message || data.response || fallbackMessage);
            }

            return data;
        }

        function resizeCoachTextarea(textarea) {
            if (!textarea) return;

            const maxHeight = Number.parseFloat(getComputedStyle(textarea).maxHeight) || 96;
            textarea.style.height = 'auto';
            const nextHeight = Math.min(textarea.scrollHeight, maxHeight);
            textarea.style.setProperty('height', `${nextHeight}px`, 'important');
            textarea.style.setProperty('--coach-textarea-height', `${nextHeight}px`);
            textarea.style.overflowY = textarea.scrollHeight > maxHeight ? 'auto' : 'hidden';
        }

        function resizeCoachTranscriptTextarea(textarea) {
            if (!textarea) return;

            const maxHeight = Number.parseFloat(getComputedStyle(textarea).maxHeight) || 160;
            textarea.style.height = 'auto';
            const nextHeight = Math.min(textarea.scrollHeight, maxHeight);
            textarea.style.setProperty('height', `${nextHeight}px`, 'important');
            textarea.style.overflowY = textarea.scrollHeight > maxHeight ? 'auto' : 'hidden';
        }

        function coachTranscriptElements() {
            return {
                panel: document.getElementById('coachVoiceTranscriptPanel'),
                textarea: document.getElementById('coachVoiceTranscript'),
                status: document.getElementById('coachVoiceTranscriptStatus'),
                input: document.getElementById('chatMsg')
            };
        }

        function setCoachVoiceTranscriptVisible(isVisible) {
            const { panel } = coachTranscriptElements();
            if (panel) {
                panel.hidden = !isVisible;
            }
        }

        function setCoachVoiceTranscriptStatus(message, type = 'info') {
            const { status } = coachTranscriptElements();
            if (!status) return;

            status.textContent = message || '';
            status.dataset.type = type;
        }

        function updateCoachComposerText(text) {
            const { input } = coachTranscriptElements();
            if (!input) return;

            input.value = String(text || '');
            resizeCoachTextarea(input);
            if (typeof queueCoachKeyboardLayout === 'function') {
                queueCoachKeyboardLayout();
            }
        }

        @include('shared.user.coach-suggested-prompts-script')

        function setCoachVoiceServerTranscribing(isTranscribing) {
            coachVoiceServerTranscribing = isTranscribing;
            const sendButton = document.getElementById('chatSendBtn');
            const voiceButton = document.getElementById('coachVoiceBtn');
            if (sendButton) {
                sendButton.disabled = isTranscribing || coachSending;
                sendButton.setAttribute('aria-busy', isTranscribing || coachSending ? 'true' : 'false');
            }
            if (voiceButton) {
                voiceButton.disabled = isTranscribing || coachSending || !coachVoicePromptSupported();
            }
            if (typeof queueCoachKeyboardLayout === 'function') {
                queueCoachKeyboardLayout();
            }
        }

        function updateCoachVoiceTranscript(text, options = {}) {
            const value = String(text || '');
            const hasText = coachVoiceSegment(value) !== '';
            const { textarea } = coachTranscriptElements();

            setCoachVoiceTranscriptVisible(Boolean(options.forceVisible || hasText || coachVoiceActive));

            if (textarea && document.activeElement !== textarea) {
                textarea.value = value;
                resizeCoachTranscriptTextarea(textarea);
            }

            if (options.syncInput !== false) {
                updateCoachComposerText(value);
            }

            if (coachVoiceActive) {
                setCoachVoiceTranscriptStatus(hasText ? 'Transcribing...' : 'Listening...');
            } else if (hasText) {
                setCoachVoiceTranscriptStatus('Ready to edit');
            }
        }

        function resetCoachVoiceTranscript(options = {}) {
            const { textarea } = coachTranscriptElements();

            coachVoiceBaseText = '';
            coachVoiceFinalText = '';
            coachVoiceInterimText = '';
            coachVoiceTranscriptEditedAt = 0;
            coachVoiceStopEditBaseline = 0;
            setCoachVoiceServerTranscribing(false);

            if (textarea) {
                textarea.value = '';
                resizeCoachTranscriptTextarea(textarea);
            }

            if (options.clearComposer) {
                updateCoachComposerText('');
            }

            setCoachVoiceTranscriptStatus('', 'info');
            setCoachVoiceTranscriptVisible(false);
            if (typeof queueCoachKeyboardLayout === 'function') {
                queueCoachKeyboardLayout();
            }
        }

        function handleCoachMessageInput(textarea) {
            resizeCoachTextarea(textarea);

            const { panel, textarea: transcript } = coachTranscriptElements();
            const value = String(textarea?.value || '');

            if (!panel || panel.hidden) {
                if (typeof queueCoachKeyboardLayout === 'function') {
                    queueCoachKeyboardLayout();
                }
                return;
            }

            if (!coachVoiceActive && coachVoiceSegment(value) === '') {
                resetCoachVoiceTranscript();
                return;
            }

            if (transcript && document.activeElement !== transcript) {
                transcript.value = value;
                resizeCoachTranscriptTextarea(transcript);
            }

            coachVoiceBaseText = coachVoiceSegment(value);
            coachVoiceFinalText = '';
            coachVoiceInterimText = '';
            coachVoiceTranscriptEditedAt = Date.now();
            setCoachVoiceTranscriptStatus(coachVoiceActive ? 'Listening...' : 'Ready to edit');
            if (typeof queueCoachKeyboardLayout === 'function') {
                queueCoachKeyboardLayout();
            }
        }

        function handleCoachTranscriptInput(textarea) {
            const value = String(textarea?.value || '');

            resizeCoachTranscriptTextarea(textarea);
            updateCoachComposerText(value);
            setCoachVoiceTranscriptVisible(true);

            coachVoiceBaseText = coachVoiceSegment(value);
            coachVoiceFinalText = '';
            coachVoiceInterimText = '';
            coachVoiceTranscriptEditedAt = Date.now();
            setCoachVoiceTranscriptStatus(coachVoiceActive ? 'Listening...' : 'Editing');
            if (typeof queueCoachKeyboardLayout === 'function') {
                queueCoachKeyboardLayout();
            }
        }

        let coachKeyboardLayoutFrame = null;
        let coachKeyboardBlurTimer = null;

        function isCoachMobileLayout() {
            return document.body?.classList.contains('user-mobile-shell')
                || window.matchMedia('(max-width: 767.98px)').matches;
        }

        function getCoachVisualViewportMetrics() {
            const viewport = window.visualViewport;
            const heightCandidates = [
                Number(viewport?.height || 0),
                Number(window.innerHeight || 0),
                Number(document.documentElement.clientHeight || 0)
            ].filter((value) => value > 0);
            const height = heightCandidates.length ? Math.min(...heightCandidates) : 0;

            return {
                height: height || window.innerHeight || document.documentElement.clientHeight || 0,
                offsetTop: Number(viewport?.offsetTop || 0)
            };
        }

        function isCoachFullscreenActive() {
            return Boolean(document.fullscreenElement) || Boolean(document.body?.classList.contains('user-app-fullscreen'));
        }

        function setCoachRootPx(name, value) {
            if (Number.isFinite(value) && value >= 0) {
                document.documentElement.style.setProperty(name, `${Math.round(value)}px`);
            }
        }

        function syncCoachKeyboardLayout() {
            coachKeyboardLayoutFrame = null;

            const page = document.getElementById('ai-coach-page');
            const input = document.getElementById('chatMsg');
            const body = document.body;
            if (!page || !input || !body) {
                body?.classList.remove('coach-mobile-page-active', 'coach-input-focused', 'coach-keyboard-open');
                return;
            }

            const mobileLayout = isCoachMobileLayout();
            const inputFocused = document.activeElement === input;
            const viewport = getCoachVisualViewportMetrics();
            const visualHeight = viewport.height;
            const focusedState = mobileLayout && inputFocused;
            const fullscreenState = mobileLayout && isCoachFullscreenActive();

            body.classList.add('coach-mobile-page-active');
            body.classList.toggle('coach-input-focused', focusedState);
            body.classList.toggle('coach-keyboard-open', focusedState);
            body.classList.toggle('coach-fullscreen-active', fullscreenState);

            if (visualHeight > 0) {
                setCoachRootPx('--coach-visual-vh', visualHeight);
                setCoachRootPx('--coach-visual-offset-top', Math.max(0, viewport.offsetTop));

                const visualBottom = viewport.offsetTop + visualHeight;
                const contentShell = page.closest('.db-content') || document.getElementById('mob-content') || page.parentElement || page;
                const contentTop = Math.max(0, Number(contentShell.getBoundingClientRect?.().top || 0));
                const pageTop = Math.max(0, Number(page.getBoundingClientRect().top || 0));
                const contentHeight = Math.max(260, visualBottom - contentTop);
                const pageHeight = Math.max(240, visualBottom - pageTop);
                const layoutHeight = Math.max(
                    Number(window.innerHeight || 0),
                    Number(document.documentElement.clientHeight || 0),
                    visualHeight
                );
                const keyboardInset = focusedState ? Math.max(0, layoutHeight - visualBottom) : 0;
                const composerHeight = Math.max(56, Number(document.getElementById('coach-input-area')?.getBoundingClientRect?.().height || 0));

                setCoachRootPx('--coach-content-vh', contentHeight);
                setCoachRootPx('--coach-page-vh', pageHeight);
                setCoachRootPx('--coach-keyboard-inset', keyboardInset);
                setCoachRootPx('--coach-composer-height', composerHeight);
            }

            if (focusedState) {
                resizeCoachTextarea(input);
                const box = document.getElementById('chatBox');
                if (box) {
                    box.scrollTop = box.scrollHeight;
                }
                if (fullscreenState) {
                    document.getElementById('mob-content')?.scrollTo({ top: 0, behavior: 'auto' });
                } else {
                    document.getElementById('coach-input-area')?.scrollIntoView({
                        block: 'end',
                        inline: 'nearest',
                        behavior: 'auto'
                    });
                }
            }
        }

        function queueCoachKeyboardLayout(delay = 0) {
            if (coachKeyboardLayoutFrame !== null) {
                window.cancelAnimationFrame(coachKeyboardLayoutFrame);
                coachKeyboardLayoutFrame = null;
            }

            if (delay > 0) {
                window.setTimeout(() => queueCoachKeyboardLayout(), delay);
                return;
            }

            coachKeyboardLayoutFrame = window.requestAnimationFrame(syncCoachKeyboardLayout);
        }

        function initializeCoachKeyboardLayout() {
            const input = document.getElementById('chatMsg');
            const body = document.body;
            if (!input || !body || input.dataset.coachKeyboardBound === 'true') return;

            body.classList.add('coach-mobile-page-active');
            input.dataset.coachKeyboardBound = 'true';

            input.addEventListener('focus', () => {
                if (coachKeyboardBlurTimer) {
                    window.clearTimeout(coachKeyboardBlurTimer);
                    coachKeyboardBlurTimer = null;
                }
                queueCoachKeyboardLayout();
                queueCoachKeyboardLayout(120);
                queueCoachKeyboardLayout(320);
            });

            input.addEventListener('blur', () => {
                coachKeyboardBlurTimer = window.setTimeout(() => {
                    document.body?.classList.remove('coach-input-focused', 'coach-keyboard-open');
                    queueCoachKeyboardLayout();
                }, 120);
            });

            input.addEventListener('input', () => queueCoachKeyboardLayout());
            window.addEventListener('resize', () => queueCoachKeyboardLayout(), { passive: true });
            window.addEventListener('orientationchange', () => queueCoachKeyboardLayout(180), { passive: true });
            document.addEventListener('fullscreenchange', () => queueCoachKeyboardLayout(80));
            window.visualViewport?.addEventListener('resize', () => queueCoachKeyboardLayout(), { passive: true });
            window.visualViewport?.addEventListener('scroll', () => queueCoachKeyboardLayout(), { passive: true });
            window.addEventListener('pagehide', () => {
                document.body?.classList.remove('coach-mobile-page-active', 'coach-input-focused', 'coach-keyboard-open', 'coach-fullscreen-active');
            });

            queueCoachKeyboardLayout();
        }

        function setCoachSending(isSending) {
            coachSending = isSending;
            const sendButton = document.getElementById('chatSendBtn');
            const voiceButton = document.getElementById('coachVoiceBtn');
            const input = document.getElementById('chatMsg');

            if (sendButton) {
                sendButton.disabled = isSending || coachVoiceServerTranscribing;
                sendButton.setAttribute('aria-busy', isSending || coachVoiceServerTranscribing ? 'true' : 'false');
            }
            if (voiceButton) {
                voiceButton.disabled = isSending || coachVoiceServerTranscribing || !coachVoicePromptSupported();
            }
            if (input) {
                input.setAttribute('aria-busy', isSending ? 'true' : 'false');
            }
        }

        function coachVoiceLocale() {
            return document.documentElement.lang || navigator.language || 'en-US';
        }

        function coachVoiceSegment(text) {
            return String(text || '').replace(/\s+/g, ' ').trim();
        }

        const coachVoiceDuplicateSafeWords = new Set([
            'i', "i'm", 'the', 'a', 'an', 'and', 'to', 'of', 'for', 'in', 'on', 'it', 'is', 'was',
            'were', 'am', 'are', 'my', 'we', 'you', 'that', 'this', 'with', 'um', 'uh', 'like'
        ]);

        function coachVoiceNormalize(text) {
            return coachVoiceSegment(text)
                .toLocaleLowerCase(coachVoiceLocale())
                .replace(/[^\p{L}\p{N}'\u2019\s]/gu, '')
                .replace(/\s+/g, ' ')
                .trim();
        }

        function coachVoiceWords(text) {
            return coachVoiceSegment(text).split(/\s+/).filter(Boolean);
        }

        function coachVoiceAppendWithoutOverlap(existing, addition) {
            const existingClean = coachVoiceSegment(existing);
            const additionClean = coachVoiceSegment(addition);
            if (!existingClean) return additionClean;
            if (!additionClean) return existingClean;

            const existingWords = coachVoiceWords(existingClean);
            const additionWords = coachVoiceWords(additionClean);
            const existingNormalized = existingWords.map(coachVoiceNormalize);
            const additionNormalized = additionWords.map(coachVoiceNormalize);
            const maxOverlap = Math.min(existingNormalized.length, additionNormalized.length, 96);
            let overlap = 0;

            for (let size = maxOverlap; size > 0; size -= 1) {
                const existingTail = existingNormalized.slice(existingNormalized.length - size).join(' ');
                const additionHead = additionNormalized.slice(0, size).join(' ');
                if (existingTail && existingTail === additionHead) {
                    overlap = size;
                    break;
                }
            }

            const remainder = additionWords.slice(overlap).join(' ');
            return coachVoiceSegment(existingClean + (remainder ? ' ' + remainder : ''));
        }

        function coachVoiceShouldCollapseDuplicate(size, normalizedPhrase) {
            if (!normalizedPhrase) return false;
            if (size >= 2) return true;

            return normalizedPhrase.length > 2 || coachVoiceDuplicateSafeWords.has(normalizedPhrase);
        }

        function coachVoiceCollapseDuplicates(text) {
            const words = coachVoiceWords(text);
            if (words.length < 2) return coachVoiceSegment(text);

            let index = 0;
            while (index < words.length) {
                let collapsed = false;
                const maxWindow = Math.min(96, Math.floor((words.length - index) / 2));

                for (let size = maxWindow; size > 0; size -= 1) {
                    const first = words.slice(index, index + size).map(coachVoiceNormalize).join(' ');
                    const second = words.slice(index + size, index + (size * 2)).map(coachVoiceNormalize).join(' ');

                    if (first && first === second && coachVoiceShouldCollapseDuplicate(size, first)) {
                        words.splice(index + size, size);
                        index = Math.max(0, index - size);
                        collapsed = true;
                        break;
                    }
                }

                if (!collapsed) index += 1;
            }

            return coachVoiceSegment(words.join(' '));
        }

        function coachVoiceText(...segments) {
            let merged = '';
            segments.forEach(segment => {
                const clean = coachVoiceSegment(segment);
                if (clean) {
                    merged = coachVoiceAppendWithoutOverlap(merged, clean);
                }
            });

            return coachVoiceCollapseDuplicates(merged);
        }

        function setCoachVoiceState(isActive) {
            coachVoiceActive = isActive;
            const button = document.getElementById('coachVoiceBtn');
            if (!button) return;
            const wrapper = document.querySelector('#coach-input-area .chat-input-wrapper');
            const wave = document.getElementById('coachVoiceWave');
            const transcriptValue = document.getElementById('coachVoiceTranscript')?.value || '';

            button.classList.toggle('is-recording', isActive);
            button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
            button.setAttribute('aria-label', isActive ? 'Stop voice prompt' : 'Start voice prompt');
            button.title = isActive ? 'Stop voice prompt' : 'Speak a message';
            wrapper?.classList.toggle('is-voice-recording', isActive);
            wave?.setAttribute('aria-hidden', isActive ? 'false' : 'true');
            setCoachVoiceTranscriptVisible(isActive || coachVoiceSegment(transcriptValue) !== '');
            setCoachVoiceTranscriptStatus(isActive ? 'Listening...' : (coachVoiceSegment(transcriptValue) ? 'Ready to edit' : ''));

            const icon = button.querySelector('i');
            if (icon) {
                icon.className = isActive ? 'fa-solid fa-stop' : 'fa-solid fa-microphone';
            }
        }

        function coachVoiceCaptureSupported() {
            return Boolean(navigator.mediaDevices?.getUserMedia && window.MediaRecorder);
        }

        function coachVoicePromptSupported() {
            return Boolean(CoachSpeechRecognition || coachVoiceCaptureSupported());
        }

        function initializeCoachVoicePrompt() {
            const button = document.getElementById('coachVoiceBtn');
            if (!button || coachVoicePromptSupported()) return;

            button.disabled = true;
            button.classList.add('is-disabled');
            button.title = 'Voice prompt is not supported in this browser';
            button.setAttribute('aria-label', 'Voice prompt is not supported in this browser');
        }

        function ensureCoachVoiceRecognition() {
            if (coachVoiceRecognition || !CoachSpeechRecognition) {
                return coachVoiceRecognition;
            }

            coachVoiceRecognition = new CoachSpeechRecognition();
            coachVoiceRecognition.continuous = true;
            coachVoiceRecognition.interimResults = true;
            coachVoiceRecognition.maxAlternatives = 1;

            coachVoiceRecognition.onresult = function (event) {
                if (!coachVoiceActive) return;

                let interimText = '';

                for (let i = event.resultIndex; i < event.results.length; i += 1) {
                    const result = event.results[i];
                    const transcript = result?.[0]?.transcript || '';

                    if (result.isFinal) {
                        coachVoiceFinalText = coachVoiceText(coachVoiceFinalText, transcript);
                    } else {
                        interimText = coachVoiceText(interimText, transcript);
                    }
                }

                coachVoiceInterimText = interimText;
                updateCoachVoiceTranscript(
                    coachVoiceText(coachVoiceBaseText, coachVoiceFinalText, coachVoiceInterimText),
                    { forceVisible: true }
                );
            };

            coachVoiceRecognition.onerror = function (event) {
                console.warn('Coach voice prompt error:', event?.error || event);
                coachVoiceStopRequested = true;
                stopCoachVoiceRecording();
                setCoachVoiceState(false);
                setCoachVoiceTranscriptStatus('Microphone unavailable', 'error');
                showCoachFeedback('Microphone transcription could not start. Check browser microphone permission and try again.', 'error');
            };

            coachVoiceRecognition.onend = function () {
                const transcript = document.getElementById('coachVoiceTranscript')?.value || '';
                setCoachVoiceState(false);
                if (coachVoiceServerTranscribing) {
                    setCoachVoiceTranscriptStatus('Finalizing transcript...');
                    return;
                }
                if (coachVoiceSegment(transcript) !== '') {
                    setCoachVoiceTranscriptStatus('Ready to edit');
                } else if (!coachVoiceStopRequested) {
                    showCoachFeedback('No speech was detected. Try the microphone again or type your message.', 'info');
                }
            };

            return coachVoiceRecognition;
        }

        function selectCoachVoiceRecordingMimeType() {
            if (!window.MediaRecorder) return '';

            return coachVoiceServerMimeTypes.find(type => {
                try {
                    return MediaRecorder.isTypeSupported(type);
                } catch (error) {
                    return false;
                }
            }) || '';
        }

        function coachVoiceFileExtension(mimeType) {
            const normalized = String(mimeType || '').split(';')[0].toLowerCase();

            if (normalized.includes('mp4') || normalized.includes('m4a')) return 'm4a';
            if (normalized.includes('ogg')) return 'ogg';
            if (normalized.includes('wav')) return 'wav';

            return 'webm';
        }

        function cleanupCoachVoiceMediaStream() {
            if (coachVoiceMediaStream) {
                coachVoiceMediaStream.getTracks().forEach(track => track.stop());
            }

            coachVoiceMediaStream = null;
            coachVoiceMediaRecorder = null;
        }

        async function startCoachVoiceRecording() {
            if (!coachVoiceCaptureSupported()) return false;

            coachVoiceRecordedChunks = [];
            coachVoiceRecordingMimeType = selectCoachVoiceRecordingMimeType();
            coachVoiceMediaStream = await navigator.mediaDevices.getUserMedia({
                audio: {
                    echoCancellation: true,
                    noiseSuppression: true,
                    autoGainControl: true
                }
            });

            const options = coachVoiceRecordingMimeType ? { mimeType: coachVoiceRecordingMimeType } : {};
            coachVoiceMediaRecorder = new MediaRecorder(coachVoiceMediaStream, options);

            coachVoiceMediaRecorder.addEventListener('dataavailable', event => {
                if (event.data && event.data.size > 0) {
                    coachVoiceRecordedChunks.push(event.data);
                }
            });

            coachVoiceMediaRecorder.addEventListener('error', event => {
                console.warn('Coach voice recording error:', event?.error || event);
                setCoachVoiceServerTranscribing(false);
                setCoachVoiceTranscriptStatus('Live transcript only', 'error');
            });

            coachVoiceMediaRecorder.addEventListener('stop', () => {
                const mimeType = coachVoiceRecordingMimeType || coachVoiceMediaRecorder?.mimeType || 'audio/webm';
                const chunks = coachVoiceRecordedChunks.slice();
                const editBaseline = coachVoiceStopEditBaseline || Date.now();

                cleanupCoachVoiceMediaStream();
                coachVoiceRecordedChunks = [];
                coachVoiceStopEditBaseline = 0;

                if (!chunks.length) {
                    setCoachVoiceServerTranscribing(false);
                    return;
                }

                const blob = new Blob(chunks, { type: mimeType });
                if (blob.size > 0) {
                    transcribeCoachVoiceRecording(blob, mimeType, editBaseline);
                } else {
                    setCoachVoiceServerTranscribing(false);
                }
            });

            coachVoiceMediaRecorder.start();

            return true;
        }

        function stopCoachVoiceRecording() {
            const recorder = coachVoiceMediaRecorder;
            if (recorder && recorder.state !== 'inactive') {
                coachVoiceStopEditBaseline = Date.now();
                setCoachVoiceServerTranscribing(true);
                setCoachVoiceTranscriptStatus('Finalizing transcript...');
                recorder.stop();
                return;
            }

            cleanupCoachVoiceMediaStream();
        }

        async function transcribeCoachVoiceRecording(blob, mimeType, editBaseline) {
            const currentText = document.getElementById('coachVoiceTranscript')?.value || document.getElementById('chatMsg')?.value || '';
            const formData = new FormData();
            const filename = `coach-voice.${coachVoiceFileExtension(mimeType)}`;

            formData.append('audio', blob, filename);
            formData.append('previous_transcript', currentText);
            setCoachVoiceServerTranscribing(true);
            setCoachVoiceTranscriptVisible(true);
            setCoachVoiceTranscriptStatus(currentText.trim() ? 'Checking transcript...' : 'Finalizing transcript...');

            try {
                const response = await coachFetch(coachEndpoint('transcribeUrl', @json(route('user.coach.transcribe'))), {
                    method: 'POST',
                    body: formData
                });
                const data = await coachJson(response, 'Voice transcription is not available right now.');
                const transcript = coachVoiceSegment(data.transcript || '');

                if (!transcript) {
                    setCoachVoiceTranscriptStatus(currentText.trim() ? 'Ready to edit' : 'No speech detected');
                    if (!currentText.trim()) {
                        showCoachFeedback('No speech was detected. Try the microphone again or type your message.', 'info');
                    }
                    return;
                }

                const userEditedAfterStop = coachVoiceTranscriptEditedAt > editBaseline;
                if (!userEditedAfterStop || coachVoiceSegment(currentText) === '') {
                    updateCoachVoiceTranscript(transcript, { forceVisible: true });
                    setCoachVoiceTranscriptStatus('AI transcript ready');
                    showCoachFeedback('');
                } else {
                    setCoachVoiceTranscriptStatus('Edited text kept');
                    showCoachFeedback('A higher-accuracy transcript came back, but your manual edits were kept.', 'info');
                }
            } catch (error) {
                console.warn('Coach server transcription failed:', error);
                setCoachVoiceTranscriptStatus(currentText.trim() ? 'Ready to edit' : 'Live transcript only', currentText.trim() ? 'info' : 'error');
                showCoachFeedback(currentText.trim()
                    ? 'Server transcription was unavailable, so your editable live transcript was kept.'
                    : (error.message || 'Voice transcription is not available right now.'), currentText.trim() ? 'info' : 'error');
            } finally {
                setCoachVoiceServerTranscribing(false);
            }
        }

        async function startCoachVoicePrompt() {
            if (coachLoadingConversation) {
                showCoachFeedback('Wait for the conversation to load before recording.', 'info');
                return;
            }
            if (coachSending || coachVoiceActive || coachVoiceStarting || coachVoiceServerTranscribing || coachReviewPromptHandoffPending) return;

            if (!coachVoicePromptSupported()) {
                initializeCoachVoicePrompt();
                return;
            }

            const input = document.getElementById('chatMsg');
            const recognition = CoachSpeechRecognition ? ensureCoachVoiceRecognition() : null;
            coachVoiceBaseText = input?.value.trim() || '';
            coachVoiceFinalText = '';
            coachVoiceInterimText = '';
            coachVoiceStopRequested = false;
            coachVoiceStarting = true;
            let recordingStarted = false;
            let recognitionStarted = false;

            updateCoachVoiceTranscript(input?.value || '', { syncInput: false, forceVisible: true });

            try {
                recordingStarted = await startCoachVoiceRecording();
            } catch (error) {
                console.warn('Coach voice recording could not start:', error);
            }

            if (recognition) {
                recognition.lang = coachVoiceLocale();
                try {
                    recognition.start();
                    recognitionStarted = true;
                } catch (error) {
                    console.warn('Coach voice prompt could not start:', error);
                }
            }

            if (!recordingStarted && !recognitionStarted) {
                coachVoiceStarting = false;
                setCoachVoiceState(false);
                setCoachVoiceTranscriptStatus('Microphone unavailable', 'error');
                showCoachFeedback('Microphone transcription could not start. Check browser microphone permission and try again.', 'error');
                return;
            }

            coachVoiceStarting = false;
            setCoachVoiceState(true);
            setCoachVoiceTranscriptStatus('Listening...');
            showCoachFeedback(recordingStarted && !recognitionStarted
                ? 'Recording audio for higher-accuracy transcription. Text will appear after you stop.'
                : '');
        }

        function stopCoachVoicePrompt() {
            coachVoiceStopRequested = true;

            if (coachVoiceRecognition && coachVoiceActive) {
                try {
                    coachVoiceRecognition.stop();
                } catch (error) {
                    console.warn('Coach voice prompt could not stop:', error);
                }
            }

            stopCoachVoiceRecording();
            setCoachVoiceState(false);
            if (coachVoiceServerTranscribing) {
                setCoachVoiceTranscriptStatus('Finalizing transcript...');
            }
        }

        function toggleCoachVoicePrompt() {
            if (coachVoiceActive) {
                stopCoachVoicePrompt();
                return;
            }

            startCoachVoicePrompt();
        }

        async function confirmCoachAction(options) {
            const show = window.SpeakReadyConfirm?.show || window.SpeakReadyMobileConfirm?.show;
            if (show) return show(options);

            return window.confirm(options?.message || 'Are you sure you want to continue?');
        }

        function coachHistoryButtonMarkup(id, title, iconClass) {
            return `
                <button class="coach-actions-history" type="button" role="menuitem" data-conversation-id="${id}" onclick="loadConversation(${id}); closeCoachActions();">
                    <i class="${iconClass}" aria-hidden="true"></i>
                    <span>${escapeHtml(title || 'New Conversation')}</span>
                </button>
            `;
        }

        function syncCoachActionsMenu(action, payload = {}) {
            const menu = document.getElementById('coachActionsMenu');
            if (!menu) return;

            const headings = Array.from(menu.querySelectorAll('.coach-actions-heading'));
            const recentHeading = headings.find(heading => heading.textContent.trim() === 'Recent history');
            const olderHeading = headings.find(heading => heading.textContent.trim() === 'Older history');

            if (action === 'add') {
                menu.querySelectorAll('.coach-actions-empty').forEach(empty => {
                    if (empty.textContent.trim() === coachEmptyRecentText) empty.remove();
                });

                menu.querySelectorAll('.coach-actions-history').forEach(item => item.classList.remove('active'));
                const existingItem = menu.querySelector(`[data-conversation-id="${payload.id}"]`);
                if (recentHeading && !existingItem) {
                    recentHeading.insertAdjacentHTML('afterend', coachHistoryButtonMarkup(payload.id, payload.title, 'fa-regular fa-message'));
                }
                menu.querySelector(`[data-conversation-id="${payload.id}"]`)?.classList.add('active');
                return;
            }

            if (action === 'delete' && payload.id) {
                menu.querySelectorAll(`[data-conversation-id="${payload.id}"]`).forEach(item => item.remove());
            }

            if (action === 'clear') {
                menu.querySelectorAll('.coach-actions-history, .coach-actions-empty').forEach(item => item.remove());
            }

            const recentHasItems = recentHeading && recentHeading.nextElementSibling?.classList.contains('coach-actions-history');
            const olderHasItems = olderHeading && olderHeading.nextElementSibling?.classList.contains('coach-actions-history');

            if (recentHeading && !recentHasItems) {
                recentHeading.insertAdjacentHTML('afterend', `<div class="coach-actions-empty">${coachEmptyRecentText}</div>`);
            }
            if (olderHeading && !olderHasItems) {
                olderHeading.insertAdjacentHTML('afterend', `<div class="coach-actions-empty">${coachEmptyOlderText}</div>`);
            }
        }

        function toggleCoachActions(event) {
            event.stopPropagation();
            const menu = document.getElementById('coachActionsMenu');
            const toggle = document.getElementById('coachActionsToggle');
            const willOpen = !menu.classList.contains('open');

            menu.classList.toggle('open', willOpen);
            toggle.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
        }

        function closeCoachActions() {
            const menu = document.getElementById('coachActionsMenu');
            const toggle = document.getElementById('coachActionsToggle');

            if (menu) menu.classList.remove('open');
            if (toggle) toggle.setAttribute('aria-expanded', 'false');
        }

        function handleCoachFiles(input) {
            const incomingFiles = Array.from(input.files || []);
            const acceptedFiles = [];
            const rejectedFiles = [];

            incomingFiles.forEach(file => {
                const extension = (file.name.split('.').pop() || '').toLowerCase();

                if (!coachAllowedExtensions.includes(extension)) {
                    rejectedFiles.push(`${file.name} is not a supported interview file type.`);
                    return;
                }

                if (file.size > coachMaxFileBytes) {
                    rejectedFiles.push(`${file.name} is larger than the 5MB upload limit.`);
                    return;
                }

                acceptedFiles.push(file);
            });

            const availableSlots = Math.max(0, coachMaxFiles - coachSelectedFiles.length);
            coachSelectedFiles = coachSelectedFiles.concat(acceptedFiles.slice(0, availableSlots));
            if (acceptedFiles.length > availableSlots) {
                rejectedFiles.push('You can attach up to 3 files at a time.');
            }

            input.value = '';
            renderCoachAttachments();
            showCoachFeedback(rejectedFiles[0] || '', rejectedFiles.length ? 'error' : 'info');
        }

        function renderCoachAttachments() {
            const preview = document.getElementById('chatAttachmentPreview');
            if (!preview) return;

            if (!coachSelectedFiles.length) {
                preview.classList.remove('has-files');
                preview.innerHTML = '';
                return;
            }

            preview.classList.add('has-files');
            preview.innerHTML = coachSelectedFiles.map((file, index) => `
                <div class="chat-attachment-chip">
                    <i class="fa-solid ${coachFileIcon(file.name)}" aria-hidden="true"></i>
                    <span title="${escapeHtml(file.name)}">${escapeHtml(file.name)}</span>
                    <small>${formatFileSize(file.size)}</small>
                    <button class="chat-attachment-remove" type="button" aria-label="Remove ${escapeHtml(file.name)}" onclick="removeCoachAttachment(${index})">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>
            `).join('');
        }

        function removeCoachAttachment(index) {
            coachSelectedFiles.splice(index, 1);
            renderCoachAttachments();
        }

        function clearCoachAttachments() {
            coachSelectedFiles = [];
            renderCoachAttachments();
        }

        function coachFileIcon(fileName) {
            const extension = (fileName.split('.').pop() || '').toLowerCase();
            if (extension === 'pdf') return 'fa-file-pdf';
            if (['doc', 'docx', 'odt', 'rtf', 'txt', 'md'].includes(extension)) return 'fa-file-lines';
            if (['html', 'htm', 'json'].includes(extension)) return 'fa-file-code';
            if (['csv', 'xls', 'xlsx'].includes(extension)) return 'fa-file-excel';
            if (['ppt', 'pptx'].includes(extension)) return 'fa-file-powerpoint';
            if (['png', 'jpg', 'jpeg', 'webp', 'gif', 'bmp', 'tif', 'tiff', 'heic', 'heif'].includes(extension)) return 'fa-file-image';
            return 'fa-file';
        }

        function formatFileSize(bytes) {
            if (bytes < 1024) return `${bytes} B`;
            if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1).replace(/\.0$/, '')} KB`;
            return `${(bytes / (1024 * 1024)).toFixed(1).replace(/\.0$/, '')} MB`;
        }

        function renderBubbleAttachments(files) {
            if (!files.length) return '';

            return `
                <div class="chat-attachment-bubble">
                    ${files.map(file => `
                        <div class="chat-attachment-bubble-item">
                            <i class="fa-solid ${coachFileIcon(file.name)}" aria-hidden="true"></i>
                            <span>${escapeHtml(file.name)}</span>
                        </div>
                    `).join('')}
                </div>
            `;
        }

        function renderCoachUserAvatar() {
            if (coachUserPhotoUrl) {
                return `<img class="coach-user-avatar-img" src="${escapeHtml(coachUserPhotoUrl)}" alt="Avatar">`;
            }

            return escapeHtml(coachUserInitial || 'U');
        }

        function coachEndpoint(datasetKey, fallback) {
            return document.getElementById('ai-coach-page')?.dataset[datasetKey] || fallback;
        }

        function readCoachReviewPromptHandoff() {
            const storageKey = 'speakready.aiCoach.reviewPrompt';
            let prompt = '';

            try {
                const url = new URL(window.location.href);
                if (url.searchParams.get('review_intent') === 'possible_answer') {
                    const serverPrompt = @json($coachReviewHandoffPrompt ?? '');
                    const serverAnswerId = @json($coachReviewHandoffAnswerId ?? null);
                    const answerId = url.searchParams.get('review_answer_id') || '';
                    if (/^[1-9]\d*$/.test(answerId) && String(serverAnswerId) === answerId && typeof serverPrompt === 'string' && serverPrompt.trim()) {
                        prompt = serverPrompt;
                        coachReviewAnswerIdHandoff = answerId;
                    }
                    url.searchParams.delete('review_intent');
                    url.searchParams.delete('review_answer_id');
                    url.searchParams.delete('review_prompt');
                    try { window.history.replaceState({}, document.title, url.toString()); } catch (error) {}
                    try { window.sessionStorage.removeItem(storageKey); } catch (error) {}
                    return String(prompt || '').trim().slice(0, 30000);
                }
                prompt = url.searchParams.get('review_prompt') || '';
                if (prompt) {
                    const answerId = url.searchParams.get('review_answer_id') || '';
                    coachReviewAnswerIdHandoff = /^[1-9]\d*$/.test(answerId) ? answerId : null;
                    url.searchParams.delete('review_prompt');
                    url.searchParams.delete('review_answer_id');
                    try { window.history.replaceState({}, document.title, url.toString()); } catch (error) {}
                    try { window.sessionStorage.removeItem(storageKey); } catch (error) {}
                }
            } catch (error) {
                prompt = '';
            }

            if (!prompt) {
                try {
                    const raw = window.sessionStorage.getItem(storageKey);
                    if (!raw) return '';
                    window.sessionStorage.removeItem(storageKey);
                    const payload = JSON.parse(raw);
                    prompt = typeof payload === 'string' ? payload : payload?.prompt;
                    coachReviewAnswerIdHandoff = typeof payload === 'object' && payload?.reviewAnswerId
                        ? String(payload.reviewAnswerId).replace(/[^0-9]/g, '').slice(0, 12)
                        : null;
                } catch (error) {
                    prompt = '';
                }
            }

            return String(prompt || '').trim().slice(0, 10000);
        }

        function sendCoachReviewPromptHandoff() {
            const prompt = readCoachReviewPromptHandoff();
            if (!prompt) return;

            const input = document.getElementById('chatMsg');
            if (!input || coachSending) return;

            resetCoachVoiceTranscript();
            input.value = prompt;
            resizeCoachTextarea(input);
            showCoachFeedback('Sending your saved answer to AI Coach...', 'info');
            coachReviewPromptHandoffPending = true;
            window.setTimeout(() => {
                coachReviewPromptHandoffPending = false;
                sendMsg();
            }, 80);
        }

        async function sendMsg(options = {}) {
            const isSuggestedPrompt = typeof options.suggestedPrompt === 'string';
            if (coachReviewPromptHandoffPending) {
                showCoachFeedback('Sending your saved answer to AI Coach...', 'info');
                return;
            }
            if (coachVoiceStarting) {
                showCoachFeedback('Wait for the microphone to start before sending.', 'info');
                return;
            }
            if (coachLoadingConversation) {
                showCoachFeedback('Wait for the conversation to load before sending.', 'info');
                return;
            }
            if (coachVoiceActive) {
                if (isSuggestedPrompt) {
                    showCoachFeedback('Stop the voice recording before choosing a suggestion.', 'info');
                    return;
                }
                stopCoachVoicePrompt();
            }

            if (coachVoiceServerTranscribing) {
                showCoachFeedback('Finishing the higher-accuracy voice transcript. Review it before sending.', 'info');
                return;
            }

            const ta = document.getElementById('chatMsg');
            const box = document.getElementById('chatBox');
            const text = isSuggestedPrompt ? options.suggestedPrompt.trim() : ta.value.trim();
            const files = isSuggestedPrompt ? [] : coachSelectedFiles.slice();
            const displayText = text || (files.length ? 'Please review the attached interview file(s).' : '');
            if(!displayText || coachSending) return;
            const sendViewToken = coachViewToken;
            const suggestedTopicAtSend = isSuggestedPrompt ? options.suggestedTopic : null;
            setCoachSending(true);
            showCoachFeedback('');

            // Create user bubble
            const userMsgDiv = document.createElement('div');
            userMsgDiv.className = 'd-flex justify-content-end mt-3 dynamic-msg';
            userMsgDiv.style.gap = '12px';
            userMsgDiv.innerHTML = `
                    <div class="chat-bubble bubble-user">
                        ${escapeHtml(displayText).replace(/\n/g, '<br>')}
                        ${renderBubbleAttachments(files)}
                    </div>
                    <div class="coach-user-avatar">
                        ${renderCoachUserAvatar()}
                    </div>
            `;
            box.insertBefore(userMsgDiv, document.getElementById('typingIndicator'));
            
            if (!isSuggestedPrompt) {
                ta.value = '';
                resizeCoachTextarea(ta);
                resetCoachVoiceTranscript();
                clearCoachAttachments();
            }
            box.scrollTop = box.scrollHeight;
            
            // Show typing
            const typing = document.getElementById('typingIndicator');
            typing.classList.remove('d-none');
            typing.classList.add('d-flex');
            box.scrollTop = box.scrollHeight;

            try {
                const formData = new FormData();
                formData.append('message', displayText);
                formData.append('history', JSON.stringify(coachChatHistory));
                if (currentConversationId) {
                    formData.append('conversation_id', currentConversationId);
                }
                if (coachReviewAnswerIdHandoff && !isSuggestedPrompt) {
                    formData.append('review_answer_id', coachReviewAnswerIdHandoff);
                }
                files.forEach(file => formData.append('coach_attachments[]', file));

                const response = await coachFetch(coachEndpoint('chatUrl', @json(route('user.coach.chat'))), {
                    method: 'POST',
                    body: formData
                });
                const data = await coachJson(response, 'Could not send your message. Please try again.');
                if (sendViewToken !== coachViewToken) {
                    typing.classList.remove('d-flex');
                    typing.classList.add('d-none');
                    return;
                }
                const aiResponse = data.response;
                if (!isSuggestedPrompt) coachReviewAnswerIdHandoff = null;
                
                if (data.conversation_id && !currentConversationId) {
                    currentConversationId = data.conversation_id;
                    adoptCoachSuggestedConversation(data.conversation_id);
                    setCoachTitle(data.title || 'New Conversation');
                    syncCoachActionsMenu('add', { id: data.conversation_id, title: data.title || 'New Conversation' });

                    // Add to sidebar if we just created it
                    const recentDiv = document.querySelector('#conversationsList > div:nth-child(2)'); // The first 'No recent conversations' or item
                    if (recentDiv && recentDiv.textContent.includes('No recent')) {
                        recentDiv.outerHTML = ''; // Remove empty message
                    }
                    
                    const newItem = document.createElement('div');
                    newItem.className = 'history-item active';
                    newItem.id = 'conv-' + data.conversation_id;
                    newItem.innerHTML = `
                        <div class="d-flex align-items-center flex-grow-1" onclick="loadConversation(${data.conversation_id})">
                            <i class="fa-regular fa-message"></i> 
                            <span class="text-truncate" style="max-width: 150px;">${escapeHtml(data.title || 'New Conversation')}</span>
                        </div>
                        <button type="button" class="btn btn-link text-danger p-0 ms-2" onclick="deleteConversation(${data.conversation_id})">
                            <i class="fa-solid fa-trash-can" style="margin:0;"></i>
                        </button>
                    `;
                    document.getElementById('conversationsList').insertBefore(newItem, document.querySelector('#conversationsList > div:nth-child(1)').nextSibling);
                }

                // Update History
                const historyContent = files.length
                    ? `${displayText}\n\nAttached interview file(s):\n${files.map(file => `- ${file.name}`).join('\n')}`
                    : displayText;
                coachChatHistory.push({ role: 'user', content: historyContent });
                coachChatHistory.push({ role: 'ai', content: aiResponse });
                if (!ta.value.trim()) {
                    syncCoachSuggestedPrompts(historyContent, data.response_quality?.request_focus_areas, suggestedTopicAtSend);
                }

                // Remove typing indicator
                typing.classList.remove('d-flex');
                typing.classList.add('d-none');

                // Add AI Message
                const aiMsgDiv = document.createElement('div');
                aiMsgDiv.className = 'coach-msg-row mt-3 dynamic-msg';
                aiMsgDiv.innerHTML = `
                        <div class="coach-avatar">
                            <i class="fa-solid fa-robot"></i>
                        </div>
                        <div class="chat-bubble bubble-ai">
                            ${formatMarkdown(aiResponse)}
                        </div>
                `;
                box.insertBefore(aiMsgDiv, typing);
                box.scrollTop = box.scrollHeight;
            } catch (error) {
                if (sendViewToken !== coachViewToken) return;
                console.error('Error:', error);
                typing.classList.remove('d-flex');
                typing.classList.add('d-none');
                
                const errorMsgDiv = document.createElement('div');
                errorMsgDiv.className = 'coach-msg-row mt-3 dynamic-msg';
                errorMsgDiv.innerHTML = `
                        <div class="coach-avatar">
                            <i class="fa-solid fa-triangle-exclamation"></i>
                        </div>
                        <div class="chat-bubble bubble-ai" style="color:#ef4444; border-color:#ef4444">
                            ${escapeHtml(error.message || 'Sorry, I encountered an error communicating with the AI. Please try again later.')}
                        </div>
                `;
                box.insertBefore(errorMsgDiv, typing);
                box.scrollTop = box.scrollHeight;
                if (!isSuggestedPrompt) {
                    if (!ta.value.trim()) {
                        ta.value = text;
                        resizeCoachTextarea(ta);
                    }
                    updateCoachVoiceTranscript(text, { syncInput: false, forceVisible: Boolean(text) });
                    if (files.length) {
                        coachSelectedFiles = files.slice(0, coachMaxFiles);
                        renderCoachAttachments();
                    }
                }
            } finally {
                setCoachSending(false);
                resizeCoachTextarea(ta);
            }
        }
        
        function escapeHtml(unsafe) {
            return String(unsafe || '')
                 .replace(/&/g, "&amp;")
                 .replace(/</g, "&lt;")
                 .replace(/>/g, "&gt;")
                 .replace(/"/g, "&quot;")
                 .replace(/'/g, "&#039;");
        }

        function formatInlineMarkdown(text) {
            return highlightCoachImportantWords(escapeHtml(text))
                .replace(/`([^`]+)`/g, '<code>$1</code>')
                .replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>')
                .replace(/\*(.*?)\*/g, '<em>$1</em>');
        }

        function highlightCoachImportantWords(html) {
            const importantTerms = [
                'job-specific practice step',
                'verified story index',
                'competency map',
                'truthful answers',
                'never invent experience',
                'interview question',
                'saved answer',
                'target role',
                'job description',
                'practice answer',
                'priority action',
                'next step',
                'result',
                'evidence',
                'specific example',
                'STAR',
                'resume',
                'CV',
                'skills',
                'certificate',
                'truthful',
                'verify',
                'practice',
                'interview'
            ];

            const pattern = new RegExp(`\\b(${importantTerms
                .map(term => term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
                .join('|')})\\b`, 'gi');

            return String(html || '').replace(pattern, '<span class="coach-important">$1</span>');
        }

        function flushList(listItems, ordered, parts) {
            if (!listItems.length) return;

            const tag = ordered ? 'ol' : 'ul';
            parts.push(`<${tag}>${listItems.map(item => `<li>${formatInlineMarkdown(item)}</li>`).join('')}</${tag}>`);
            listItems.length = 0;
        }

        function formatMarkdown(text) {
            const normalized = String(text || '')
                .replace(/\r\n/g, '\n')
                .replace(/\n{3,}/g, '\n\n')
                .trim();

            if (!normalized) return '<div class="ai-response"><p>No response yet.</p></div>';

            const parts = [];
            const listItems = [];
            let listOrdered = false;

            normalized.split('\n').forEach(rawLine => {
                const line = rawLine.trim();

                if (!line) {
                    flushList(listItems, listOrdered, parts);
                    return;
                }

                const bullet = line.match(/^[-*]\s+(.+)$/);
                const numbered = line.match(/^\d+[.)]\s+(.+)$/);

                if (bullet || numbered) {
                    const ordered = Boolean(numbered);

                    if (listItems.length && ordered !== listOrdered) {
                        flushList(listItems, listOrdered, parts);
                    }

                    listOrdered = ordered;
                    listItems.push((bullet || numbered)[1]);
                    return;
                }

                flushList(listItems, listOrdered, parts);

                const plainHeading = line.match(/^\*\*([^*]{2,60})\*\*:?\s*$/);
                const colonHeading = line.match(/^([A-Za-z][A-Za-z\s/&-]{2,48}):$/);

                if (plainHeading || colonHeading) {
                    parts.push(`<span class="ai-section-title">${formatInlineMarkdown((plainHeading || colonHeading)[1])}</span>`);
                    return;
                }

                parts.push(`<p>${formatInlineMarkdown(line)}</p>`);
            });

            flushList(listItems, listOrdered, parts);

            return `<div class="ai-response">${parts.join('')}</div>`;
        }
        
        function newConversation(options = {}) {
            if (coachSending || coachVoiceActive || coachVoiceStarting || coachVoiceServerTranscribing || coachReviewPromptHandoffPending) {
                showCoachFeedback('Finish the current message or voice prompt before switching conversations.', 'info');
                return;
            }
            coachViewToken++;
            coachLoadingConversation = false;
            rememberCoachSuggestedDraft();
            coachReviewAnswerIdHandoff = null;
            const shouldFocusInput = options.focusInput === true;

            // Reset state
            coachChatHistory = [];
            currentConversationId = null;
            resetCoachSuggestedPrompts();
            setCoachTitle('New conversation');
            showCoachFeedback('');
            resetCoachVoiceTranscript();
            
            // Remove active classes from sidebar
            document.querySelectorAll('.history-item').forEach(el => el.classList.remove('active'));
            document.querySelectorAll('#coachActionsMenu .coach-actions-history').forEach(el => el.classList.remove('active'));

            // Remove all dynamic messages
            document.querySelectorAll('.dynamic-msg').forEach(e => e.remove());
            clearCoachAttachments();
            
            // Focus the input
            const ta = document.getElementById('chatMsg');
            ta.value = '';
            resizeCoachTextarea(ta);
            startCoachSuggestedDraft();
            if (shouldFocusInput) {
                ta.focus();
            } else {
                ta.blur();
                document.body?.classList.remove('coach-input-focused', 'coach-keyboard-open');
                queueCoachKeyboardLayout(80);
            }
        }

        async function loadConversation(id) {
            if (coachSending || coachVoiceActive || coachVoiceStarting || coachVoiceServerTranscribing || coachReviewPromptHandoffPending) {
                showCoachFeedback('Finish the current message or voice prompt before switching conversations.', 'info');
                return;
            }
            const loadViewToken = ++coachViewToken;
            coachLoadingConversation = true;

            try {
                const response = await coachFetch(coachEndpoint('conversationUrl', @json(url('/coach/conversation'))) + '/' + encodeURIComponent(id));
                const data = await coachJson(response, 'Failed to load conversation');
                if (loadViewToken !== coachViewToken) return;
                rememberCoachSuggestedDraft();
                
                // Update State
                currentConversationId = data.conversation.id;
                setCoachTitle(data.conversation.title || 'New Conversation');
                showCoachFeedback('');
                resetCoachVoiceTranscript();
                coachChatHistory = [];
                
                // Update UI active state
                document.querySelectorAll('.history-item').forEach(el => el.classList.remove('active'));
                const activeItem = document.getElementById('conv-' + id);
                if (activeItem) activeItem.classList.add('active');
                document.querySelectorAll('#coachActionsMenu .coach-actions-history').forEach(el => {
                    el.classList.toggle('active', el.dataset.conversationId === String(id));
                });
                
                // Clear chatbox
                document.querySelectorAll('.dynamic-msg').forEach(e => e.remove());
                
                const box = document.getElementById('chatBox');
                const typing = document.getElementById('typingIndicator');
                
                // Render messages
                data.conversation.messages.forEach(msg => {
                    coachChatHistory.push({ role: msg.role, content: msg.content });
                    
                    const msgDiv = document.createElement('div');
                    if (msg.role === 'user') {
                        msgDiv.className = 'd-flex justify-content-end mt-3 dynamic-msg';
                        msgDiv.style.gap = '12px';
                        msgDiv.innerHTML = `
                                <div class="chat-bubble bubble-user">${escapeHtml(msg.content).replace(/\n/g, '<br>')}</div>
                                <div class="coach-user-avatar">
                                    ${renderCoachUserAvatar()}
                                </div>
                        `;
                    } else {
                        msgDiv.className = 'coach-msg-row mt-3 dynamic-msg';
                        msgDiv.innerHTML = `
                                <div class="coach-avatar">
                                    <i class="fa-solid fa-robot"></i>
                                </div>
                                <div class="chat-bubble bubble-ai">
                                    ${formatMarkdown(msg.content)}
                                </div>
                        `;
                    }
                    box.insertBefore(msgDiv, typing);
                });
                const lastUserMessage = [...data.conversation.messages].reverse().find(msg => msg.role === 'user');
                const lastCoachMessage = [...data.conversation.messages].reverse().find(msg => msg.role === 'ai');
                syncCoachSuggestedPrompts(
                    lastUserMessage?.content || '',
                    lastCoachMessage?.quality_metadata?.request_focus_areas,
                    null,
                    true
                );
                restoreCoachSuggestedDraft(id);
                box.scrollTop = box.scrollHeight;

            } catch (error) {
                if (loadViewToken !== coachViewToken) return;
                console.error(error);
                showCoachFeedback('Could not load conversation. Please try again.', 'error');
            } finally {
                if (loadViewToken === coachViewToken) coachLoadingConversation = false;
            }
        }

        async function deleteConversation(id) {
            closeCoachActions();
            const confirmed = await confirmCoachAction({
                title: 'Delete conversation?',
                message: 'This conversation will be permanently removed.',
                action: 'Delete',
                variant: 'danger'
            });
            if (!confirmed) return;
            
            try {
                const response = await coachFetch(coachEndpoint('conversationUrl', @json(url('/coach/conversation'))) + '/' + encodeURIComponent(id), {
                    method: 'DELETE'
                });
                await coachJson(response, 'Failed to delete conversation');
                
                // Remove from UI
                const item = document.getElementById('conv-' + id);
                if (item) item.remove();
                syncCoachActionsMenu('delete', { id });
                
                // If it was the active conversation, start a new one
                if (String(currentConversationId) === String(id)) {
                    newConversation();
                }
            } catch (error) {
                console.error(error);
                showCoachFeedback('Could not delete conversation. Please try again.', 'error');
            }
        }

        function deleteCurrentConversation() {
            if (!currentConversationId) {
                closeCoachActions();
                showCoachFeedback('No active conversation to delete.', 'info');
                return;
            }

            deleteConversation(currentConversationId);
        }

        async function clearCoachHistory() {
            closeCoachActions();

            const confirmed = await confirmCoachAction({
                title: 'Clear coach history?',
                message: 'This will permanently remove all AI Coach conversations.',
                action: 'Clear All',
                variant: 'danger'
            });
            if (!confirmed) return;

            try {
                const response = await coachFetch(coachEndpoint('clearUrl', @json(route('user.coach.clear'))), {
                    method: 'DELETE'
                });
                await coachJson(response, 'Failed to clear conversations');

                document.querySelectorAll('.history-item').forEach(item => item.remove());
                syncCoachActionsMenu('clear');
                const list = document.getElementById('conversationsList');
                if (list) {
                    const recentHeading = list.querySelector('div:first-child');
                    const olderHeading = Array.from(list.children).find(child => child.textContent.trim() === 'Older');
                    const recentEmpty = document.createElement('div');
                    recentEmpty.style.cssText = 'padding:0 16px; font-size:.8rem; color:var(--tx3);';
                    recentEmpty.textContent = 'No recent conversations';

                    const olderEmpty = document.createElement('div');
                    olderEmpty.style.cssText = 'padding:0 16px; font-size:.8rem; color:var(--tx3);';
                    olderEmpty.textContent = 'No older conversations';

                    if (recentHeading && !recentHeading.nextElementSibling?.textContent.includes('No recent')) {
                        recentHeading.insertAdjacentElement('afterend', recentEmpty);
                    }
                    if (olderHeading && !olderHeading.nextElementSibling?.textContent.includes('No older')) {
                        olderHeading.insertAdjacentElement('afterend', olderEmpty);
                    }
                }
                newConversation({ focusInput: false });
            } catch (error) {
                console.error(error);
                showCoachFeedback('Could not clear conversation history. Please try again.', 'error');
            }
        }

        document.getElementById('chatMsg')?.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
                e.preventDefault();
                sendMsg();
            }
        });

        document.getElementById('coachFiles')?.addEventListener('change', function () {
            handleCoachFiles(this);
        });

        document.addEventListener('click', function (event) {
            const actions = document.getElementById('coachActions');
            if (actions && !actions.contains(event.target)) {
                closeCoachActions();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                closeCoachActions();
            }
        });

        document.addEventListener('DOMContentLoaded', function () {
            initializeCoachVoicePrompt();
            initializeCoachKeyboardLayout();
            sendCoachReviewPromptHandoff();

        });

        initializeCoachKeyboardLayout();
    </script>
</div>

@push('scripts')
<script>
    document.addEventListener("DOMContentLoaded", function() {
        if (typeof window.createSpeakReadyTour !== 'function') return;

        const stepsMobile = [
            { element: '#coachHero', popover: { title: 'AI Coach Hub', description: 'Use this page when you need interview strategy, resume review, answer feedback, or a focused next practice step.', side: 'bottom', align: 'start' }},
            { element: '.coach-chat-header', popover: { title: 'Current Conversation', description: 'The header shows the active coaching thread so you know whether you are starting fresh or continuing prior context.', side: 'bottom', align: 'start' }},
            { element: '#coachActionsToggle', popover: { title: 'Conversation Actions', description: 'Open this menu to start a new conversation, revisit recent history, delete the current chat, or clear old coaching threads.', side: 'bottom', align: 'end' }},
            { element: '#chatBox', popover: { title: 'Coach Messages', description: 'Your AI Coach responds here with interview prep, resume, job-description, certificate, and career guidance.', side: 'bottom', align: 'center' }},
            { element: '#welcomeMsg', popover: { title: 'Truthful Coaching', description: 'The coach uses your competency map and verified stories to improve answers without inventing experience.', side: 'bottom', align: 'start' }},
            { element: '#coachAttachBtn', popover: { title: 'Attach Evidence', description: 'Upload a resume, certificate, job description, or supporting file so the coach can tailor feedback to real material.', side: 'top', align: 'center' }},
            { element: '#chatMsg', popover: { title: 'Ask A Question', description: 'Type a draft answer, prep concern, target role, or coaching request here.', side: 'top', align: 'center' }},
            { element: '#coachVoiceBtn', popover: { title: 'Voice Prompt', description: 'Record a spoken prompt, then review and edit its transcript before sending it to the coach.', side: 'top', align: 'center' }},
            { element: '#chatSendBtn', popover: { title: 'Send To Coach', description: 'Send your typed or transcribed prompt with any attached context to receive a response in this conversation.', side: 'top', align: 'center' }},
            { element: '.coach-disclaimer', popover: { title: 'Check Advice', description: 'AI can be wrong. Check advice and share only true facts.', side: 'bottom', align: 'center' }}
        ];

        const stepsDesktop = [
            { element: '#coachHero', popover: { title: 'AI Coach Hub', description: 'Use this page when you need interview strategy, resume review, answer feedback, or a focused next practice step.', side: 'bottom', align: 'start' }},
            { element: '.coach-chat-header', popover: { title: 'Current Conversation', description: 'The header shows the active coaching thread so you know whether you are starting fresh or continuing prior context.', side: 'bottom', align: 'start' }},
            { element: '#coachActionsToggle', popover: { title: 'Conversation Actions', description: 'Open this menu to start a new conversation, revisit recent history, delete the current chat, or clear old coaching threads.', side: 'bottom', align: 'end' }},
            { element: '#chatBox', popover: { title: 'Coach Messages', description: 'Your AI Coach responds here with interview prep, resume, job-description, certificate, and career guidance.', side: 'bottom', align: 'center' }},
            { element: '#welcomeMsg', popover: { title: 'Truthful Coaching', description: 'The coach uses your competency map and verified stories to improve answers without inventing experience.', side: 'bottom', align: 'start' }},
            { element: '#coachAttachBtn', popover: { title: 'Attach Evidence', description: 'Upload a resume, certificate, job description, or supporting file so the coach can tailor feedback to real material.', side: 'top', align: 'center' }},
            { element: '#chatMsg', popover: { title: 'Ask A Question', description: 'Type a draft answer, prep concern, target role, or coaching request here.', side: 'top', align: 'center' }},
            { element: '#coachVoiceBtn', popover: { title: 'Voice Prompt', description: 'Record a spoken prompt, then review and edit its transcript before sending it to the coach.', side: 'top', align: 'center' }},
            { element: '#chatSendBtn', popover: { title: 'Send To Coach', description: 'Send your typed or transcribed prompt with any attached context to receive a response in this conversation.', side: 'top', align: 'center' }},
            { element: '.coach-disclaimer', popover: { title: 'Check Advice', description: 'AI can be wrong. Check advice and share only true facts.', side: 'bottom', align: 'center' }}
        ];

        window.createSpeakReadyTour({
            completionKey: 'onboarding_completed_coach',
            serverDetectedMobile: true,
            stepsMobile,
            stepsDesktop,
            autoStartDelay: 500,
        });
    });
</script>
@endpush
@endsection
