// music-smooth: synthesizes the explainer's smooth launch track (no samples, no outside audio) into a WAV file.
//
//   swiftc -O docs/videos/explainer/music-smooth.swift -o target/explainer-music-smooth
//   target/explainer-music-smooth <out.wav> [--seconds 56]
//
// A warmer, softer alternative to music.swift: 120 BPM with a half-time feel, Fmaj7 - G6 - Am7 - Cmaj7/E (one chord
// per 2-second bar), an electric piano, a soft pad, a bell arpeggio through a ping-pong delay, a round kick on beats
// 1 and 3, a quiet shaker, a chord swell into the benchmarks and a Cmaj9 ending. Every scene start of index.html
// (5, 11, 18, 28, 38, 43.5, 49.5 s) is on a beat and gets a soft sub swell with a shimmer. When the scene times in
// index.html change, change `scenes` below too.
// Exit 0 = written; 1 = a step failed; 2 = wrong usage.
import Foundation

let sr = 44_100
let beat = 0.5
let bar = beat * 4
let scenes: [Double] = [5, 11, 18, 28, 38, 43.5, 49.5]

var seconds = 56.0
var args = Array(CommandLine.arguments.dropFirst())
guard !args.isEmpty else {
    FileHandle.standardError.write(Data("usage: music-smooth <out.wav> [--seconds 56]\n".utf8))
    exit(2)
}
let outPath = args.removeFirst()
if args.count == 2, args[0] == "--seconds", let s = Double(args[1]), s > 1 { seconds = s }

let n = Int(seconds * Double(sr))
var musicL = [Float](repeating: 0, count: n), musicR = [Float](repeating: 0, count: n)
var drumL = [Float](repeating: 0, count: n), drumR = [Float](repeating: 0, count: n)
var reverbSend = [Float](repeating: 0, count: n)
var delaySend = [Float](repeating: 0, count: n)
var duck = [Float](repeating: 1, count: n)

func freq(_ midi: Int) -> Double { 440 * pow(2, Double(midi - 69) / 12) }
func inRange(_ t: Double, _ a: Double, _ b: Double) -> Bool { t >= a && t < b }

var seed: UInt32 = 0x0BAD_5EED
func noise() -> Float {
    seed = seed &* 1_664_525 &+ 1_013_904_223
    return Float(Int32(bitPattern: seed)) / Float(Int32.max)
}

/// Adds a generator at time `at` for `length` seconds to a stereo bus, with a pan and reverb and delay sends.
func add(_ l: inout [Float], _ r: inout [Float], at: Double, length: Double, pan: Float = 0, reverb: Float = 0,
         delay: Float = 0, _ gen: (Double) -> Float) {
    let start = Int(at * Double(sr))
    let gl = sqrt((1 - pan) / 2), gr = sqrt((1 + pan) / 2)
    for i in 0..<Int(length * Double(sr)) {
        let j = start + i
        if j < 0 { continue }
        if j >= n { break }
        let v = gen(Double(i) / Double(sr))
        l[j] += v * gl
        r[j] += v * gr
        reverbSend[j] += v * reverb
        delaySend[j] += v * delay
    }
}

// MARK: - Harmony

typealias Chord = (root: Int, tones: [Int])
let progression: [Chord] = [
    (29, [53, 57, 60, 64]),  // Fmaj7
    (31, [55, 59, 62, 64]),  // G6
    (33, [57, 60, 64, 67]),  // Am7
    (28, [55, 59, 60, 64]),  // Cmaj7/E
]
let ending: Chord = (36, [55, 59, 62, 64, 67])  // Cmaj9
func chord(at t: Double) -> Chord { t >= 49.5 ? ending : progression[Int(t / bar) % 4] }

func padGain(_ t: Double) -> Float { t < 5 ? 0.11 : (t < 49.5 ? 0.09 : 0.13) }
func keysGain(_ t: Double) -> Float { t < 5 ? 0.10 : (inRange(t, 38, 43.5) ? 0.09 : 0.12) }
func bellGain(_ t: Double) -> Float {
    switch t {
    case ..<5: return 0.0
    case ..<11: return 0.045
    case ..<28: return 0.06
    case ..<38: return 0.075
    case ..<43.5: return 0.05
    case ..<49.5: return 0.065
    default: return 0.04
    }
}
func kickOn(_ t: Double) -> Bool { inRange(t, 11, 38) || inRange(t, 43.5, 49.5) }
func shakerOn(_ t: Double) -> Bool { inRange(t, 18, 38) || inRange(t, 43.5, 49.5) }
func snapOn(_ t: Double) -> Bool { inRange(t, 28, 38) || inRange(t, 43.5, 49.5) }

// MARK: - Pad and electric piano

var t0 = 0.0
while t0 < seconds {
    let c = chord(at: t0)
    let isEnd = t0 >= 49.5
    let dur = isEnd ? seconds - t0 : bar
    // Pad: two detuned, nearly pure tones per chord tone, slow attack and long release.
    for (k, m) in c.tones.enumerated() {
        let f = freq(m)
        let pan = Float(k) / Float(max(1, c.tones.count - 1)) * 0.8 - 0.4
        let g = padGain(t0)
        add(&musicL, &musicR, at: t0, length: dur + 1.2, pan: pan, reverb: 0.5) { t in
            let att = min(1, t / 1.0)
            let rel = t > dur ? max(0, 1 - (t - dur) / 1.2) : 1
            let w = 2 * Double.pi * f * t
            let v = sin(w * 1.002) + sin(w * 0.998) + 0.3 * sin(2 * w) + 0.08 * sin(3 * w)
            return Float(v * 0.25 * att * rel) * g
        }
    }
    // Electric piano (two-operator FM): the chord on beat 1, and softly again on the "and" of 2.
    for (hit, offset) in [(0, 0.0), (1, beat * 1.5)] where !(isEnd && hit == 1) {
        let at = t0 + offset
        let level: Float = hit == 0 ? 1 : 0.55
        let length = isEnd ? dur : 1.8
        for m in c.tones {
            let f = freq(m)
            let g = keysGain(t0) * level
            add(&musicL, &musicR, at: at, length: length, pan: 0, reverb: 0.35) { t in
                let index = 0.25 + 1.2 * exp(-t * 3)
                let v = sin(2 * .pi * f * t + index * sin(2 * .pi * f * t))
                let env = min(1, t / 0.004) * exp(-t * (isEnd ? 0.7 : 1.9))
                return Float(v * env * 0.22) * g
            }
        }
    }
    t0 = isEnd ? seconds : t0 + bar
}

// MARK: - Bell arpeggio (8th notes, an octave up) into the ping-pong delay

let pattern = [0, 1, 2, 3, 2, 1, 3, 2]
var step = 0
var ta = 5.0
while ta < seconds - 1 {
    let g = bellGain(ta)
    if g > 0 {
        let c = chord(at: ta)
        let m = c.tones[pattern[step % pattern.count] % c.tones.count] + 12
        let f = freq(m)
        add(&musicL, &musicR, at: ta, length: 0.9, pan: step % 2 == 0 ? -0.2 : 0.2, reverb: 0.4, delay: 0.5) { t in
            let env = min(1, t / 0.002) * exp(-t * 5)
            return Float((sin(2 * .pi * f * t) + 0.12 * sin(2 * .pi * f * 3.01 * t) * exp(-t * 12)) * env) * g
        }
    }
    step += 1
    ta += beat / 2
}

// MARK: - Sub bass: long, round notes on the root (half-bar notes once the drums start)

var tb = 5.0
while tb < seconds - 0.5 {
    let c = chord(at: tb)
    let half = kickOn(tb) && tb < 49.5
    let len = tb >= 49.5 ? seconds - tb : (half ? bar / 2 : bar)
    let f = freq(c.root + 12)
    add(&musicL, &musicR, at: tb, length: len) { t in
        let env = min(1, t / 0.03) * (0.75 + 0.25 * exp(-t * 4)) * max(0, min(1, (len - t) / 0.08))
        return Float((sin(2 * .pi * f * t) + 0.12 * sin(4 * .pi * f * t)) * env) * 0.2
    }
    tb += len
}

// MARK: - Soft drums: a round kick on 1 and 3 (it ducks the music gently), a shaker, a rim snap on 2 and 4

var beatIndex = 0
var tk = 0.0
while tk < seconds - 2.5 {
    if kickOn(tk), beatIndex % 2 == 0 {
        var phase = 0.0
        add(&drumL, &drumR, at: tk, length: 0.5) { t in
            phase += 2 * .pi * (40 + 70 * exp(-t * 28)) / Double(sr)
            return Float(sin(phase) * exp(-t * 6) * min(1, t / 0.002)) * 0.42
        }
        let start = Int(tk * Double(sr))
        for i in 0..<Int(0.45 * Double(sr)) where start + i < n {
            duck[start + i] = min(duck[start + i], Float(1 - 0.28 * exp(-Double(i) / Double(sr) * 7)))
        }
    }
    if shakerOn(tk) {
        for s in 0..<4 {
            var a = Float(0)
            let accent: Float = s % 2 == 1 ? 1 : 0.55
            add(&drumL, &drumR, at: tk + Double(s) * beat / 4, length: 0.06, pan: 0.3) { t in
                let x = noise()
                let hp = x - a
                a = x
                return hp * Float(sin(.pi * min(1, t / 0.06))) * 0.035 * accent
            }
        }
    }
    if snapOn(tk), beatIndex % 2 == 1 {
        var lp1 = Float(0), lp2 = Float(0)
        add(&drumL, &drumR, at: tk, length: 0.18, pan: -0.1, reverb: 0.7) { t in
            let x = noise()
            lp1 += 0.3 * (x - lp1)
            lp2 += 0.06 * (x - lp2)
            let tone = Float(sin(2 * .pi * 1_800 * t)) * 0.3
            return ((lp1 - lp2) + tone) * Float(exp(-t * 30)) * 0.16
        }
    }
    beatIndex += 1
    tk += beat
}

// MARK: - Swell into the benchmarks (25.5 to 28 s): the next chord fades in from nothing

do {
    let c = chord(at: 28)
    for m in c.tones {
        let f = freq(m + 12)
        add(&musicL, &musicR, at: 25.5, length: 2.5, reverb: 0.6) { t in
            let p = t / 2.5
            return Float(sin(2 * .pi * f * t) * p * p * p) * 0.05
        }
    }
    var a = Float(0)
    add(&musicL, &musicR, at: 25.5, length: 2.5, reverb: 0.6) { t in
        let x = noise()
        let hp = x - a
        a = x
        let p = Float(t / 2.5)
        return hp * p * p * 0.05
    }
}

// MARK: - Scene changes: a sub swell and a high shimmer of the new chord

for s in scenes {
    let strength: Float = (s == 28 || s == 49.5) ? 1.0 : 0.6
    add(&drumL, &drumR, at: s, length: 2.0) { t in
        Float(sin(2 * .pi * 48 * t) * min(1, t / 0.01) * exp(-t * 2.2)) * 0.22 * strength
    }
    for (k, m) in chord(at: s).tones.prefix(3).enumerated() {
        let f = freq(m + 24)
        add(&musicL, &musicR, at: s + Double(k) * 0.06, length: 2.5, pan: Float(k) * 0.4 - 0.4, reverb: 0.8) { t in
            Float(sin(2 * .pi * f * t) * min(1, t / 0.01) * exp(-t * 1.6)) * 0.03 * strength
        }
    }
}

// MARK: - Effects: ping-pong delay (a dotted 8th) and a Schroeder reverb

let delaySamples = Int(0.375 * Double(sr))
var delayL = [Float](repeating: 0, count: n), delayR = [Float](repeating: 0, count: n)
for i in delaySamples..<n {
    delayL[i] = delaySend[i - delaySamples] * 0.6 + delayR[i - delaySamples] * 0.42
    delayR[i] = delayL[i - delaySamples]
}
for i in 0..<n { reverbSend[i] += (delayL[i] + delayR[i]) * 0.3 }

func reverb(_ input: [Float], offset: Int) -> [Float] {
    var out = [Float](repeating: 0, count: n)
    for d in [1687, 1601, 2053, 2251] {
        let length = d + offset
        var buf = [Float](repeating: 0, count: length)
        var idx = 0, lp: Float = 0
        for i in 0..<n {
            let y = buf[idx]
            lp = y * 0.55 + lp * 0.45
            buf[idx] = input[i] + lp * 0.86
            idx = (idx + 1) % length
            out[i] += y * 0.25
        }
    }
    for d in [347, 113] {
        let length = d + offset / 2
        var buf = [Float](repeating: 0, count: length)
        var idx = 0
        for i in 0..<n {
            let b = buf[idx]
            let y = -out[i] + b
            buf[idx] = out[i] + b * 0.6
            idx = (idx + 1) % length
            out[i] = y
        }
    }
    return out
}
let wetL = reverb(reverbSend, offset: 0), wetR = reverb(reverbSend, offset: 31)

// MARK: - Mix, fades, soft clip, normalize to -1 dBFS, write 16-bit stereo WAV

var outL = [Float](repeating: 0, count: n), outR = [Float](repeating: 0, count: n)
var peak: Float = 0
let fadeOut = 3.0
for i in 0..<n {
    let t = Double(i) / Double(sr)
    var g = Float(min(1, t / 1.2))
    if t > seconds - fadeOut { g *= Float(max(0, (seconds - t) / fadeOut)) }
    let l = tanh((musicL[i] * duck[i] + drumL[i] + delayL[i] * 0.5 + wetL[i] * 0.35) * g)
    let r = tanh((musicR[i] * duck[i] + drumR[i] + delayR[i] * 0.5 + wetR[i] * 0.35) * g)
    outL[i] = l; outR[i] = r
    peak = max(peak, abs(l), abs(r))
}
let scale = peak > 0 ? Float(0.89) / peak : 1

var data = Data()
func le<T: FixedWidthInteger>(_ v: T) { withUnsafeBytes(of: v.littleEndian) { data.append(contentsOf: $0) } }
data.append(contentsOf: Array("RIFF".utf8)); le(UInt32(36 + n * 4))
data.append(contentsOf: Array("WAVEfmt ".utf8)); le(UInt32(16)); le(UInt16(1)); le(UInt16(2))
le(UInt32(sr)); le(UInt32(sr * 4)); le(UInt16(4)); le(UInt16(16))
data.append(contentsOf: Array("data".utf8)); le(UInt32(n * 4))
data.reserveCapacity(44 + n * 4)
for i in 0..<n {
    le(Int16(max(-1, min(1, outL[i] * scale)) * 32767))
    le(Int16(max(-1, min(1, outR[i] * scale)) * 32767))
}
do {
    try data.write(to: URL(fileURLWithPath: outPath))
} catch {
    FileHandle.standardError.write(Data("music-smooth: \(error)\n".utf8))
    exit(1)
}
print(String(format: "written: %.1f s, peak before normalize %.2f → %@", seconds, peak, outPath))
