        const coachSuggestedPrompts = (() => {
            const pools = {
                answers: [
                    'How can I make this answer more specific?',
                    'What detail would strengthen my answer?',
                    'How can I make my answer shorter and clearer?',
                    'Can you help me structure my answer?',
                    'What should I say first in my answer?',
                    'How can I end my answer strongly?'
                ],
                star: [
                    'Which part of my STAR answer needs work?',
                    'How do I explain my actions clearly?',
                    'What result should I include in my story?',
                    'Can you help me separate Situation and Task?',
                    'How can I keep my STAR story concise?',
                    'What if my example has no measurable result?'
                ],
                resume: [
                    'How can I strengthen a resume bullet?',
                    'What should I highlight on my resume?',
                    'How do I tailor my resume to a job?',
                    'Can you review my resume summary?',
                    'How should I describe my skills on my CV?',
                    'What resume detail needs clearer evidence?'
                ],
                role: [
                    'What should I learn about this role?',
                    'Which interview questions should I practice?',
                    'How can I connect my skills to this job?',
                    'What should I research before the interview?',
                    'How do I explain why I want this role?',
                    'What questions could I ask the interviewer?'
                ],
                score: [
                    'What does my feedback say to improve first?',
                    'Which skill should I practice next?',
                    'How can I act on my interview feedback?',
                    'What may have lowered my answer score?',
                    'How can I show stronger evidence next time?',
                    'Can you turn my feedback into a practice plan?'
                ],
                salary: [
                    'How do I discuss salary expectations?',
                    'What if the offered pay is too low?',
                    'How can I negotiate salary politely?',
                    'When should I raise compensation?',
                    'How do I answer a pay range question?',
                    'What else can I discuss besides base pay?'
                ],
                career_gap: [
                    'How can I explain a career gap honestly?',
                    'What skills can I highlight after a gap?',
                    'How do I discuss time away from work?',
                    'How can I keep my gap explanation concise?',
                    'What if an interviewer asks why I left?',
                    'How do I show I am ready to return?'
                ],
                confidence: [
                    'How can I sound more confident?',
                    'What can I do when I feel nervous?',
                    'How should I handle a difficult question?',
                    'How can I slow down while answering?',
                    'What if I lose my train of thought?',
                    'How can I practice speaking clearly?'
                ],
                generic: [
                    'What should I practice next?',
                    'Can you give me one focused exercise?',
                    'What is a good next step for my interview?',
                    'How can I prepare more effectively?',
                    'Can you help me make a practice plan?',
                    'What question should I ask you next?'
                ]
            };

            const aliases = {
                answer: 'answers', interview_answer: 'answers', interview_answers: 'answers',
                star_method: 'star', star_answer: 'star',
                cv: 'resume', resume_review: 'resume',
                job: 'role', interview: 'role', role_interview: 'role', job_description: 'role',
                feedback: 'score', scores: 'score', score_feedback: 'score', answer_review: 'score',
                pay: 'salary', compensation: 'salary',
                gap: 'career_gap', employment_gap: 'career_gap',
                nervousness: 'confidence', general: 'generic'
            };

            const suggestions = document.querySelector('#ai-coach-page .coach-prompt-suggestions');
            const label = suggestions?.querySelector('.coach-prompt-label');
            const options = suggestions?.querySelector('.coach-prompt-options');
            const starterLabel = label?.textContent.trim() || 'Try asking';
            const starterPrompts = Array.from(options?.querySelectorAll('.coach-prompt-chip') || [])
                .slice(0, 3)
                .map(button => ({ topic: normalizeTopic(button.dataset.coachTopic) || 'generic', text: button.textContent.trim() }))
                .filter(item => item.text);
            let currentTopic = null;
            let currentGroup = -1;
            let mode = 'starter';
            let insertedText = null;
            let insertedPrefix = '';
            let insertedTopic = null;
            const drafts = new Map();
            let draftKey = 'new-0';
            let newDraftNumber = 0;

            document.getElementById('chatMsg')?.addEventListener('input', () => {
                insertedText = null;
                insertedPrefix = '';
                insertedTopic = null;
            });

            function normalizeTopic(topic) {
                const key = String(topic || '').toLowerCase().trim().replace(/[\s-]+/g, '_');
                return pools[key] ? key : (aliases[key] || null);
            }

            function topicFromText(text) {
                const value = String(text || '').replace(/[_-]/g, ' ');
                if (/\bSTAR\b|\bsituation[ ,]+task[ ,]+action[ ,]+result\b/i.test(value)) return 'star';
                if (/\b(?:salary|compensation|pay range|pay offer|negotiate|wage)\b/i.test(value)) return 'salary';
                if (/\b(?:career|employment|work|resume) gap\b|\bgap in (?:my )?(?:career|employment|work)\b|\btime away from work\b/i.test(value)) return 'career_gap';
                if (/\b(?:resume|résumé|CV|cover letter)\b/i.test(value)) return 'resume';
                if (/\b(?:score|scoring|feedback|rubric|readiness|evaluation)\b/i.test(value)) return 'score';
                if (/\b(?:confiden(?:t|ce)|nervous|anxious|anxiety|freeze|stammer|stage fright)\b/i.test(value)) return 'confidence';
                if (/\b(?:answer|response|example|story|tell me about yourself)\b/i.test(value)) return 'answers';
                if (/\b(?:role|position|job description|interview question|interviewer|interview|target job)\b/i.test(value)) return 'role';
                return null;
            }

            function focusTopic(focusAreas) {
                const areas = Array.isArray(focusAreas) ? focusAreas : [focusAreas];
                const priorities = {
                    career_gap: 'career_gap', salary: 'salary', resume: 'resume',
                    score: 'score', review: 'answers', introduction: 'answers',
                    weakness: 'answers', strength: 'answers', result: 'star', customer: 'answers'
                };
                for (const [area, topic] of Object.entries(priorities)) {
                    if (areas.includes(area)) return topic;
                }
                return null;
            }

            function render(items, nextLabel) {
                if (!options) return;
                const fragment = document.createDocumentFragment();
                items.forEach(item => {
                    const chip = document.createElement('button');
                    chip.type = 'button';
                    chip.className = 'coach-prompt-chip';
                    chip.dataset.coachTopic = item.topic;
                    chip.textContent = item.text;
                    chip.addEventListener('click', () => useCoachSuggestedPrompt(chip));
                    fragment.appendChild(chip);
                });
                options.replaceChildren(fragment);
                options.scrollLeft = 0;
                if (label) label.textContent = nextLabel;
                if (typeof queueCoachKeyboardLayout === 'function') queueCoachKeyboardLayout();
            }

            function showTopic(topic, clickedText = '') {
                const nextTopic = normalizeTopic(topic) || 'generic';
                const pool = pools[nextTopic];
                let nextGroup = mode === 'contextual' && currentTopic === nextTopic && currentGroup === 0 ? 1 : 0;
                if (pool.slice(nextGroup * 3, nextGroup * 3 + 3).includes(clickedText)) nextGroup = 1 - nextGroup;
                currentTopic = nextTopic;
                currentGroup = nextGroup;
                mode = 'contextual';
                render(pool.slice(nextGroup * 3, nextGroup * 3 + 3).map(text => ({ topic: nextTopic, text })), 'Follow-up questions');
            }

            function use(button) {
                const chip = button?.closest?.('.coach-prompt-chip');
                const textarea = document.getElementById('chatMsg');
                if (!chip || !textarea) return;
                if (coachVoiceStarting || coachVoiceServerTranscribing) {
                    showCoachFeedback('Wait for the voice prompt to finish before choosing a suggestion.', 'info');
                    return;
                }
                if (coachVoiceActive) {
                    showCoachFeedback('Stop the voice recording before choosing a suggested question.', 'info');
                    return;
                }
                const prompt = chip.textContent.trim();
                if (!prompt) return;
                const topic = normalizeTopic(chip.dataset.coachTopic) || 'generic';
                const previous = textarea.value;
                const wasUntouchedSuggestion = insertedText !== null && previous === insertedText;
                const draft = previous.replace(/\s+$/, '');
                const prefix = wasUntouchedSuggestion
                    ? insertedPrefix
                    : (draft.trim() ? `${draft}\n\n` : '');
                const next = `${prefix}${prompt}`;
                const isMobile = document.body?.classList.contains('user-mobile-shell')
                    || window.matchMedia('(max-width: 767.98px)').matches;

                textarea.value = next;
                insertedText = next;
                insertedPrefix = prefix;
                insertedTopic = topic;
                handleCoachMessageInput(textarea);
                showTopic(topic, prompt);
                showCoachFeedback('');

                if (!isMobile) {
                    textarea.focus();
                    textarea.setSelectionRange(textarea.value.length, textarea.value.length);
                }
            }

            function selectedTopic(message) {
                return insertedText !== null && String(message || '') === insertedText ? insertedTopic : null;
            }

            function reset() {
                currentTopic = null;
                currentGroup = -1;
                mode = 'starter';
                insertedText = null;
                insertedPrefix = '';
                insertedTopic = null;
                render(starterPrompts, starterLabel);
            }

            function sync(message, focusAreas = [], selected = null, shouldReset = false) {
                if (shouldReset) {
                    reset();
                    if (!String(message || '').trim()) return;
                }
                const topic = normalizeTopic(selected) || topicFromText(message) || focusTopic(focusAreas) || 'generic';
                insertedText = null;
                insertedPrefix = '';
                insertedTopic = null;
                if (mode === 'contextual' && currentTopic === topic && normalizeTopic(selected) === topic) return;
                showTopic(topic);
            }

            function rememberDraft() {
                const textarea = document.getElementById('chatMsg');
                if (!textarea) return;
                const untouched = insertedText !== null && textarea.value === insertedText;
                drafts.set(draftKey, {
                    value: textarea.value,
                    insertedText: untouched ? insertedText : null,
                    insertedPrefix: untouched ? insertedPrefix : '',
                    insertedTopic: untouched ? insertedTopic : null
                });
            }

            function restoreDraft(conversationId) {
                draftKey = `conversation-${conversationId}`;
                const draft = drafts.get(draftKey);
                const textarea = document.getElementById('chatMsg');
                if (!textarea) return;
                textarea.value = draft?.value || '';
                insertedText = draft?.insertedText || null;
                insertedPrefix = draft?.insertedPrefix || '';
                insertedTopic = draft?.insertedTopic || null;
                handleCoachMessageInput(textarea);
            }

            function startNewDraft() {
                draftKey = `new-${++newDraftNumber}`;
                insertedText = null;
                insertedPrefix = '';
                insertedTopic = null;
            }

            function adoptConversation(conversationId) {
                draftKey = `conversation-${conversationId}`;
                rememberDraft();
            }

            return { use, reset, sync, selectedTopic, rememberDraft, restoreDraft, startNewDraft, adoptConversation };
        })();

        function useCoachSuggestedPrompt(button) {
            coachSuggestedPrompts.use(button);
        }

        function resetCoachSuggestedPrompts() {
            coachSuggestedPrompts.reset();
        }

        function syncCoachSuggestedPrompts(message, focusAreas = [], selectedTopic = null, reset = false) {
            coachSuggestedPrompts.sync(message, focusAreas, selectedTopic, reset);
        }

        function coachSelectedSuggestedTopic(message) {
            return coachSuggestedPrompts.selectedTopic(message);
        }

        function rememberCoachSuggestedDraft() {
            coachSuggestedPrompts.rememberDraft();
        }

        function restoreCoachSuggestedDraft(conversationId) {
            coachSuggestedPrompts.restoreDraft(conversationId);
        }

        function startCoachSuggestedDraft() {
            coachSuggestedPrompts.startNewDraft();
        }

        function adoptCoachSuggestedConversation(conversationId) {
            coachSuggestedPrompts.adoptConversation(conversationId);
        }
