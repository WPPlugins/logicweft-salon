/** The new-booking sound: a short two-tone chime made with Web Audio (ADR-016), so no audio file ships. */
export function chime(host: { AudioContext?: typeof AudioContext } = window): boolean {
  const Context = host.AudioContext;
  if (!Context) return false;
  try {
    const context = new Context();
    if (context.state === 'suspended') void context.resume();
    [880, 1318.5].forEach((frequency, index) => {
      const start = context.currentTime + index * 0.18;
      const tone = context.createOscillator();
      const gain = context.createGain();
      tone.type = 'sine';
      tone.frequency.value = frequency;
      gain.gain.setValueAtTime(0.0001, start);
      gain.gain.exponentialRampToValueAtTime(0.25, start + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.4);
      tone.connect(gain).connect(context.destination);
      tone.start(start);
      tone.stop(start + 0.42);
    });
    window.setTimeout(() => void context.close(), 1000);
    return true;
  } catch {
    return false;
  }
}
