// render: turns the explainer page into an H.264 MP4, frame by frame, with WebKit and AVFoundation (macOS only).
//
//   swiftc -O docs/videos/explainer/render.swift -o target/explainer-render
//   target/explainer-render docs/videos/explainer/index.html out.mp4 [--fps 30] [--frames 0:150]
//   target/explainer-render docs/videos/explainer/index.html --still 12.5 frame.png
//
// The page is loaded with ?render. For each frame the tool calls window.__setTime(t), which pauses every
// CSS animation at t, then takes a snapshot of the 1920x1080 view and appends it to the video.
// --frames A:B renders only frames A to B-1 (a chunk); render.sh runs chunks in parallel and join.swift joins them.
// Exit 0 = written; 1 = a step failed (the reason on stderr); 2 = wrong usage.
import AppKit
import AVFoundation
import WebKit

let width = 1920
let height = 1080

func fail(_ why: String) -> Never {
    FileHandle.standardError.write(Data("render: \(why)\n".utf8))
    exit(1)
}

struct Options {
    var page: URL
    var output: URL
    var fps = 30
    var still: Double?
    var frames: Range<Int>?
}

func parse() -> Options {
    var args = Array(CommandLine.arguments.dropFirst())
    let usage = "usage: render <page.html> <out.mp4> [--fps 30] [--frames A:B] | render <page.html> --still <seconds> <out.png>\n"
    guard args.count >= 2 else {
        FileHandle.standardError.write(Data(usage.utf8))
        exit(2)
    }
    let page = URL(fileURLWithPath: args.removeFirst())
    if args.first == "--still", args.count == 3, let t = Double(args[1]) {
        return Options(page: page, output: URL(fileURLWithPath: args[2]), still: t)
    }
    var opts = Options(page: page, output: URL(fileURLWithPath: args.removeFirst()))
    while !args.isEmpty {
        let flag = args.removeFirst()
        if flag == "--fps", let v = args.first.flatMap(Int.init), v > 0 {
            opts.fps = v
            args.removeFirst()
        } else if flag == "--frames", let spec = args.first, case let parts = spec.split(separator: ":").compactMap({ Int($0) }),
                  parts.count == 2, parts[0] >= 0, parts[1] > parts[0] {
            opts.frames = parts[0]..<parts[1]
            args.removeFirst()
        } else {
            FileHandle.standardError.write(Data(usage.utf8))
            exit(2)
        }
    }
    return opts
}

/// Draws one snapshot into a pixel buffer from the writer's pool (BGRA, 1920x1080).
func pixelBuffer(from image: NSImage, pool: CVPixelBufferPool) -> CVPixelBuffer {
    var buffer: CVPixelBuffer?
    guard CVPixelBufferPoolCreatePixelBuffer(nil, pool, &buffer) == kCVReturnSuccess, let buffer else {
        fail("no pixel buffer")
    }
    var rect = NSRect(x: 0, y: 0, width: width, height: height)
    guard let cg = image.cgImage(forProposedRect: &rect, context: nil, hints: nil) else { fail("the snapshot has no bitmap") }
    CVPixelBufferLockBaseAddress(buffer, [])
    defer { CVPixelBufferUnlockBaseAddress(buffer, []) }
    guard let ctx = CGContext(
        data: CVPixelBufferGetBaseAddress(buffer), width: width, height: height, bitsPerComponent: 8,
        bytesPerRow: CVPixelBufferGetBytesPerRow(buffer), space: CGColorSpace(name: CGColorSpace.sRGB)!,
        bitmapInfo: CGImageAlphaInfo.premultipliedFirst.rawValue | CGBitmapInfo.byteOrder32Little.rawValue
    ) else { fail("no drawing context") }
    ctx.interpolationQuality = .high
    ctx.draw(cg, in: CGRect(x: 0, y: 0, width: width, height: height))
    return buffer
}

@MainActor
final class Renderer: NSObject, WKNavigationDelegate {
    let opts: Options
    let view: WKWebView
    let window: NSWindow

    init(opts: Options) {
        self.opts = opts
        let frame = NSRect(x: 0, y: 0, width: width, height: height)
        view = WKWebView(frame: frame, configuration: WKWebViewConfiguration())
        window = NSWindow(contentRect: NSRect(x: -20000, y: -20000, width: width, height: height),
                          styleMask: [.borderless], backing: .buffered, defer: false)
        super.init()
        window.contentView = view
        window.orderFrontRegardless()
        view.navigationDelegate = self
        var parts = URLComponents(url: opts.page.absoluteURL, resolvingAgainstBaseURL: true)!
        parts.query = "render"
        view.loadFileURL(parts.url!, allowingReadAccessTo: opts.page.absoluteURL.deletingLastPathComponent())
    }

    func webView(_ webView: WKWebView, didFinish navigation: WKNavigation!) {
        Task { @MainActor in
            do {
                try await run()
                exit(0)
            } catch {
                fail("\(error)")
            }
        }
    }

    func webView(_ webView: WKWebView, didFail navigation: WKNavigation!, withError error: Error) { fail("\(error)") }
    func webView(_ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: Error) {
        fail("\(error)")
    }

    func snapshot(at t: Double) async throws -> NSImage {
        _ = try await view.callAsyncJavaScript("window.__setTime(t); return true;", arguments: ["t": t], contentWorld: .page)
        let config = WKSnapshotConfiguration()
        config.snapshotWidth = NSNumber(value: width)
        config.afterScreenUpdates = true
        return try await view.takeSnapshot(configuration: config)
    }

    /// WebKit sometimes answers a snapshot with "an unknown error" (WKErrorDomain 1): try that frame again.
    func snapshotWithRetry(at t: Double) async throws -> NSImage {
        var lastError: Error?
        for attempt in 1...4 {
            do { return try await snapshot(at: t) } catch {
                lastError = error
                try await Task.sleep(nanoseconds: UInt64(attempt) * 250_000_000)
            }
        }
        throw lastError!
    }

    func run() async throws {
        let duration = try await view.callAsyncJavaScript(
            "await window.__ready; return window.__duration;", arguments: [:], contentWorld: .page) as? Double
        guard let duration else { fail("the page has no window.__duration: is it the explainer page?") }

        if let t = opts.still {
            let image = try await snapshot(at: t)
            guard let tiff = image.tiffRepresentation, let rep = NSBitmapImageRep(data: tiff),
                  let png = rep.representation(using: .png, properties: [:]) else { fail("no PNG") }
            try png.write(to: opts.output)
            print("written: still at \(t) s → \(opts.output.path)")
            return
        }

        try? FileManager.default.removeItem(at: opts.output)
        let writer = try AVAssetWriter(outputURL: opts.output, fileType: .mp4)
        let input = AVAssetWriterInput(mediaType: .video, outputSettings: [
            AVVideoCodecKey: AVVideoCodecType.h264,
            AVVideoWidthKey: width,
            AVVideoHeightKey: height,
            AVVideoCompressionPropertiesKey: [
                AVVideoAverageBitRateKey: 12_000_000,
                AVVideoProfileLevelKey: AVVideoProfileLevelH264HighAutoLevel,
                AVVideoMaxKeyFrameIntervalKey: opts.fps * 2,
            ],
        ])
        input.expectsMediaDataInRealTime = false
        let adaptor = AVAssetWriterInputPixelBufferAdaptor(assetWriterInput: input, sourcePixelBufferAttributes: [
            kCVPixelBufferPixelFormatTypeKey as String: kCVPixelFormatType_32BGRA,
            kCVPixelBufferWidthKey as String: width,
            kCVPixelBufferHeightKey as String: height,
        ])
        writer.shouldOptimizeForNetworkUse = true
        writer.add(input)
        guard writer.startWriting() else { fail("the writer did not start: \(writer.error.map { "\($0)" } ?? "")") }
        writer.startSession(atSourceTime: .zero)

        let total = Int((duration * Double(opts.fps)).rounded())
        let range = (opts.frames ?? 0..<total).clamped(to: 0..<total)
        let frames = range.count
        let started = Date()
        for f in range {
            let image = try await snapshotWithRetry(at: Double(f) / Double(opts.fps))
            while !input.isReadyForMoreMediaData { try await Task.sleep(nanoseconds: 2_000_000) }
            guard let pool = adaptor.pixelBufferPool else { fail("no pixel buffer pool") }
            // A chunk's own timeline starts at zero; join.swift places the chunks one after another.
            let time = CMTime(value: CMTimeValue(f - range.lowerBound), timescale: CMTimeScale(opts.fps))
            guard adaptor.append(pixelBuffer(from: image, pool: pool), withPresentationTime: time) else {
                fail("frame \(f) was not written: \(writer.error.map { "\($0)" } ?? "")")
            }
            if (f - range.lowerBound) % (opts.fps * 5) == 0 {
                print(String(format: "frame %d (%.0f s of video)", f, Double(f) / Double(opts.fps)))
                fflush(stdout)
            }
        }
        input.markAsFinished()
        await writer.finishWriting()
        guard writer.status == .completed else { fail("the writer ended as \(writer.status.rawValue): \(writer.error.map { "\($0)" } ?? "")") }
        print(String(format: "written: %d frames, %.1f s of video, in %.1f s → %@",
                     frames, Double(frames) / Double(opts.fps), Date().timeIntervalSince(started), opts.output.path))
    }
}

let app = NSApplication.shared
app.setActivationPolicy(.prohibited)
let renderer = MainActor.assumeIsolated { Renderer(opts: parse()) }
app.run()
