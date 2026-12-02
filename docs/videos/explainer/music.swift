// music: synthesizes the explainer's original background track (no samples, no outside audio) into a WAV file.
//
//   swiftc -O docs/videos/explainer/music.swift -o target/explainer-music
//   target/explainer-music <out.wav> [--seconds 56]
//
// 120 BPM in A minor (Am - F - C - G, one chord per 2-second bar). At 120 BPM every scene start of index.html
// (5, 11, 18, 28, 38, 43.5, 49.5 s) is on a beat; each one gets a soft impact, and a riser leads into the benchmarks.
// When the scene times in index.html change, change `scenes` below too.
// Exit 0 = written; 1 = a step failed; 2 = wrong usage.
import Foundation

let sr = 44_100
let bpm = 120.0
let beat = 60.0 / bpm
let scenes: [Double] = [5, 11, 18, 28, 38, 43.5, 49.5]

var seconds = 56.0
var args = Array(CommandLine.arguments.dropFirst())
guard !args.isEmpty else {
    FileHandle.standardError.write(Data("usage: music <out.wav> [--seconds 56]\n".utf8))
    exit(2)
}
let outPath = args.removeFirst()
if args.count == 2, args[0] == "--seconds", let s = Double(args[1]), s > 1 { seconds = s }

let n = Int(seconds * Double(sr))
var musicL = [Float](repeating: 0, count: n), musicR = [Float](repeating: 0, count: n)
var drumL = [Float](repeating: 0, count: n), drumR = [Float](repeating: 0, count: n)
var send = [Float](repeating: 0, count: n)  // mono reverb send
var duck = [Float](repeating: 1, count: n)

func freq(_ midi: Int) -> Double { 440 * pow(2, Double(midi - 69) / 12) }

/// A small deterministic noise source, so every render is the same.
var seed: UInt32 = 0x1234_5678
func noise() -> Float {
    seed = seed &* 1_664_525 &+ 1_013_904_223
    return Float(Int32(bitPattern: seed)) / Float(Int32.max)
}

/// Adds `length` seconds of a generator at time `at` to a stereo bus with a pan (-1 left … 1 right).
func add(_ l: inout [Float], _ r: inout [Float], at: Double, length: Double, pan: Float = 0, reverb: Float = 0,
         _ gen: (Double) -> Float) {
    let start = Int(at * Double(sr))
    let count = Int(length * Double(sr))
    let gl = sqrt((1 - pan) / 2), gr = sqrt((1 + pan) / 2)
    for i in 0..<count {
        let j = start + i
        if j < 0 { continue }
        if j >= n { break }
        let v = gen(Double(i) / Double(sr))
        l[j] += v * gl
        r[j] += v * gr
        if reverb > 0 { send[j] += v * reverb }
    }
}

// MARK: - Sections

func inRange(_ t: Double, _ a: Double, _ b: Double) -> Bool { t >= a && t < b }
func padGain(_ t: Double) -> Float { t < 5 ? 0.16 : (t < 49.5 ? 0.13 : 0.18) }
func arpGain(_ t: Double) -> Float {
    switch t {
    case ..<5: return 0.10
    case ..<11: return 0.08
    case ..<28: return 0.12
    case ..<38: return 0.13
    case ..<43.5: return 0.09
    case ..<49.5: return 0.12
    default: return 0.08
    }
}
func kickOn(_ t: Double, beatIndex: Int) -> Bool {
    if inRange(t, 11, 38) || inRange(t, 43.5, 49.5) { return true }
    if inRange(t, 38, 43.5) { return beatIndex % 2 == 0 }
    return false
}
func hatsOn(_ t: Double) -> Bool { inRange(t, 18, 38) || inRange(t, 43.5, 49.5) }
func clapOn(_ t: Double) -> Bool { inRange(t, 28, 38) || inRange(t, 43.5, 49.5) }
func bassOn(_ t: Double) -> Bool { inRange(t, 5, 38) || inRange(t, 43.5, 49.5) }

// MARK: - Harmony: Am, F, C, G

let chords: [(root: Int, tones: [Int])] = [(33, [57, 60, 64]), (29, [53, 57, 60]), (36, [55, 60, 64]), (31, [55, 59, 62])]
func chord(at t: Double) -> (root: Int, tones: [Int]) {
    if t >= 49.5 { return chords[0] }  // the ending holds A minor
    return chords[Int(t / (beat * 4)) % 4]
}

// Pad: two detuned soft saws per chord tone, slow attack, one bar long with an overlapping release.
let bar = beat * 4
var t0 = 0.0
while t0 < seconds {
    let c = chord(at: t0)
    let holdEnd = t0 >= 49.5 ? seconds : t0 + bar
    let length = holdEnd - t0 + 0.8
    let g = padGain(t0)
    for (k, m) in c.tones.enumerated() {
        let f = freq(m)
        let pan: Float = k == 0 ? -0.35 : (k == 1 ? 0 : 0.35)
        let dur = holdEnd - t0
        add(&musicL, &musicR, at: t0, length: length, pan: pan, reverb: 0.35) { t in
            let att = min(1, t / 0.6)
            let rel = t > dur ? max(0, 1 - (t - dur) / 0.8) : 1
            var v = 0.0
            for h in 1...6 {
                let hf = Double(h)
                v += (sin(2 * .pi * f * 1.0015 * hf * t) + sin(2 * .pi * f * 0.9985 * hf * t)) / (hf * hf * 0.9 + 0.1)
            }
            return Float(v * 0.18 * att * rel) * g
        }
    }
    t0 = t0 >= 49.5 ? seconds : t0 + bar
}

// Arpeggio: 16th notes over the chord tones, plucked, alternating pan; one octave up in the benchmarks.
let pattern = [0, 2, 1, 3, 2, 4, 1, 3]
var step = 0
var ta = 0.0
while ta < seconds - 0.3 {
    let c = chord(at: ta)
    let tones = c.tones + [c.tones[0] + 12, c.tones[1] + 12]
    var m = tones[pattern[step % pattern.count]]
    if inRange(ta, 28, 38) { m += 12 }
    if ta >= 49.5, step % 2 == 1 { step += 1; ta += beat / 4; continue }  // sparser at the end
    let f = freq(m)
    let g = arpGain(ta)
    add(&musicL, &musicR, at: ta, length: 0.35, pan: step % 2 == 0 ? -0.3 : 0.3, reverb: 0.3) { t in
        let env = exp(-t * 11) * min(1, t / 0.003)
        return Float((sin(2 * .pi * f * t) + 0.25 * sin(4 * .pi * f * t) + 0.08 * sin(6 * .pi * f * t)) * env) * g
    }
    step += 1
    ta += beat / 4
}

// Bass: 8th notes on the root; only long notes on beats 1 and 3 in "the problem" scene.
var tb = 5.0
var eighth = 0
while tb < seconds {
    if bassOn(tb) {
        let sparse = tb < 11
        if !sparse || eighth % 4 == 0 {
            let f = freq(chord(at: tb).root + 12)
            let len = sparse ? beat * 2 : beat / 2
            add(&musicL, &musicR, at: tb, length: len) { t in
                let env = min(1, t / 0.005) * (0.6 + 0.4 * exp(-t * 8)) * max(0, 1 - max(0, t - (len - 0.04)) / 0.04)
                return Float((sin(2 * .pi * f * t) + 0.3 * sin(4 * .pi * f * t)) * env) * 0.22
            }
        }
    }
    eighth += 1
    tb += beat / 2
}

// Drums: kick on the beat (it also ducks the music), hats on the off-beats, a clap on 2 and 4.
var beatIndex = 0
var tk = 0.0
while tk < seconds - 2.5 {
    if kickOn(tk, beatIndex: beatIndex) {
        var phase = 0.0
        add(&drumL, &drumR, at: tk, length: 0.45) { t in
            let f = 45 + 105 * exp(-t * 30)
            phase += 2 * .pi * f / Double(sr)
            return Float(sin(phase) * exp(-t * 7)) * 0.55
        }
        let start = Int(tk * Double(sr))
        for i in 0..<Int(0.35 * Double(sr)) where start + i < n {
            duck[start + i] = min(duck[start + i], Float(1 - 0.45 * exp(-Double(i) / Double(sr) * 9)))
        }
    }
    if hatsOn(tk) {
        var a = Float(0), b = Float(0)
        add(&drumL, &drumR, at: tk + beat / 2, length: 0.07, pan: 0.25) { t in
            let x = noise()
            let hp = x - a - b * 0.5
            b = a; a = x
            return hp * Float(exp(-t * 55)) * 0.10
        }
    }
    if clapOn(tk), beatIndex % 2 == 1 {
        var lp1 = Float(0), lp2 = Float(0)
        add(&drumL, &drumR, at: tk, length: 0.25, reverb: 0.5) { t in
            let x = noise()
            lp1 += 0.35 * (x - lp1)
            lp2 += 0.05 * (x - lp2)
            let burst = t < 0.03 ? Float(0.6 + 0.4 * cos(t * 2 * .pi / 0.01)) : 1
            return (lp1 - lp2) * burst * Float(exp(-t * 18)) * 0.5
        }
    }
    beatIndex += 1
    tk += beat
}

// Riser into the benchmarks (25 to 28 s): filtered noise that opens up, with a rising tone.
do {
    var lp = Float(0)
    var phase = 0.0
    add(&musicL, &musicR, at: 25, length: 3, reverb: 0.3) { t in
        let p = t / 3
        let cutoff = Float(0.01 + 0.5 * p * p)
        lp += cutoff * (noise() - lp)
        phase += 2 * .pi * (220 + 660 * p * p) / Double(sr)
        return (lp * 0.5 + Float(sin(phase)) * 0.05) * Float(p * p) * 0.6
    }
}

// Impacts on the scene changes: a low boom and a short filtered noise wash.
for (k, s) in scenes.enumerated() {
    let strength: Float = (s == 28 || s == 49.5) ? 1.0 : 0.6
    var lp = Float(0)
    add(&drumL, &drumR, at: s, length: 1.6, reverb: 0.4) { t in
        lp += 0.08 * (noise() - lp)
        let boom = sin(2 * .pi * (40 + 30 * exp(-t * 6)) * t) * exp(-t * 2.5)
        return (Float(boom) * 0.35 + lp * Float(exp(-t * 4)) * 0.5) * strength
    }
    _ = k
}

// MARK: - Reverb (Schroeder: four combs and two all-pass filters) on the send bus

func reverb(_ input: [Float], offset: Int) -> [Float] {
    var out = [Float](repeating: 0, count: n)
    for d in [1557, 1617, 1491, 1422] {
        let delay = d + offset
        var buf = [Float](repeating: 0, count: delay)
        var idx = 0, lp: Float = 0
        for i in 0..<n {
            let y = buf[idx]
            lp = y * 0.8 + lp * 0.2
            buf[idx] = input[i] + lp * 0.82
            idx = (idx + 1) % delay
            out[i] += y * 0.25
        }
    }
    for d in [225, 556] {
        let delay = d + offset / 2
        var buf = [Float](repeating: 0, count: delay)
        var idx = 0
        for i in 0..<n {
            let b = buf[idx]
            let y = -out[i] + b
            buf[idx] = out[i] + b * 0.5
            idx = (idx + 1) % delay
            out[i] = y
        }
    }
    return out
}
let wetL = reverb(send, offset: 0), wetR = reverb(send, offset: 23)

// MARK: - Mix, fades, soft clip, normalize to -1 dBFS, write 16-bit stereo WAV

var outL = [Float](repeating: 0, count: n), outR = [Float](repeating: 0, count: n)
var peak: Float = 0
let fadeOut = 2.5
for i in 0..<n {
    let t = Double(i) / Double(sr)
    var g = Float(min(1, t / 0.3))
    if t > seconds - fadeOut { g *= Float(max(0, (seconds - t) / fadeOut)) }
    let l = tanh((musicL[i] * duck[i] + drumL[i] + wetL[i] * 0.3) * g)
    let r = tanh((musicR[i] * duck[i] + drumR[i] + wetR[i] * 0.3) * g)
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
    FileHandle.standardError.write(Data("music: \(error)\n".utf8))
    exit(1)
}
print(String(format: "written: %.1f s, peak before normalize %.2f → %@", seconds, peak, outPath))
