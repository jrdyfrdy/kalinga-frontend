/** Two short rising tones. Browsers stay silent until the person has touched the page once. */
export const playAlertSound = () => {
  try {
    const AudioContextClass = window.AudioContext || window.webkitAudioContext;
    if (!AudioContextClass) return;

    const context = new AudioContextClass();
    const playTone = (frequency, startOffset, duration) => {
      const start = context.currentTime + startOffset;
      const oscillator = context.createOscillator();
      const gain = context.createGain();

      oscillator.type = "sine";
      oscillator.frequency.setValueAtTime(frequency, start);
      gain.gain.setValueAtTime(0.0001, start);
      gain.gain.exponentialRampToValueAtTime(0.18, start + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.0001, start + duration);

      oscillator.connect(gain).connect(context.destination);
      oscillator.start(start);
      oscillator.stop(start + duration + 0.02);
    };

    playTone(880, 0, 0.14);
    playTone(1174.66, 0.18, 0.16);
    window.setTimeout(() => context.close().catch(() => {}), 800);
  } catch (error) {
    console.warn("Unable to play the alert sound", error);
  }
};
