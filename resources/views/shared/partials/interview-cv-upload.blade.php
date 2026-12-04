<div class="setup-card-field setup-cv-upload-field">
    <label class="setup-card-label" for="interviewResumeFile">
        <span class="setup-card-label-icon" aria-hidden="true"><i class="fa-solid fa-file-lines"></i></span>
        CV or résumé <span class="setup-optional-label">Optional</span>
    </label>
    <input class="oinp" id="interviewResumeFile" name="resume_file" type="file" form="setupForm"
        accept=".pdf,.docx,.txt,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document,text/plain"
        aria-describedby="interviewResumeHelp" @error('resume_file') aria-invalid="true" @enderror>
    <small id="interviewResumeHelp" style="display:block;margin-top:.4rem;color:var(--tx3);line-height:1.45;">
        PDF, DOCX, or TXT; up to 5 MB. We use readable education and experience details to tailor practice questions. Your original file is not kept; extracted text is saved with this interview.
    </small>
    @error('resume_file')
        <div class="setup-inline-error setup-inline-error-visible" role="alert">{{ $message }}</div>
    @enderror
</div>
