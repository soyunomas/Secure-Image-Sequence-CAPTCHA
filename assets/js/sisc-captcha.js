'use strict';

document.addEventListener('DOMContentLoaded', () => {
  const messages = window.SISCCaptchaI18n || {};
  const completeMessage = messages.complete || 'Selection complete.';
  const progressMessage = messages.progress || '%1$d of %2$d selected.';

  document.querySelectorAll('.sisc-captcha').forEach((container) => {
    const expectedLength = Number.parseInt(container.dataset.siscLength || '4', 10);
    const sequenceInput = container.querySelector('input[name="sisc_sequence"]');
    const status = container.querySelector('.sisc-status');
    const reset = container.querySelector('.sisc-reset');
    const choices = Array.from(container.querySelectorAll('.sisc-choice'));
    let selected = [];

    const render = () => {
      choices.forEach((choice) => {
        const id = choice.dataset.siscId;
        const order = selected.indexOf(id);
        const badge = choice.querySelector('.sisc-order');
        const isSelected = order !== -1;
        choice.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
        choice.disabled = !isSelected && selected.length >= expectedLength;
        if (badge) badge.textContent = isSelected ? String(order + 1) : '';
      });
      if (sequenceInput) sequenceInput.value = selected.join(',');
      if (status) {
        status.textContent = selected.length === expectedLength
          ? completeMessage
          : progressMessage
            .replace('%1$d', String(selected.length))
            .replace('%2$d', String(expectedLength));
      }
    };

    choices.forEach((choice) => {
      choice.addEventListener('click', () => {
        const id = choice.dataset.siscId;
        if (!id) return;
        const index = selected.indexOf(id);
        if (index !== -1) {
          selected.splice(index, 1);
        } else if (selected.length < expectedLength) {
          selected.push(id);
        }
        render();
      });
    });

    if (reset) {
      reset.addEventListener('click', () => {
        selected = [];
        render();
        const firstChoice = choices[0];
        if (firstChoice) firstChoice.focus();
      });
    }

    render();
  });
});
