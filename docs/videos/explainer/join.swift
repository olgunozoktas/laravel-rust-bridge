// join: puts video chunks one after another into one MP4, without encoding them again (passthrough).
//
//   swiftc -O docs/videos/explainer/join.swift -o target/explainer-join
//   target/explainer-join <out.mp4> <chunk-0.mp4> <chunk-1.mp4> ...
//
// Exit 0 = written; 1 = a step failed (the reason on stderr); 2 = wrong usage.
import AVFoundation
import Foundation

let args = CommandLine.arguments
guard args.count >= 3 else {
    FileHandle.standardError.write(Data("usage: join <out.mp4> <chunk.mp4>...\n".utf8))
    exit(2)
}

func fail(_ why: String) -> Never {
    FileHandle.standardError.write(Data("join: \(why)\n".utf8))
    exit(1)
}

let out = URL(fileURLWithPath: args[1])
let chunks = args.dropFirst(2).map { URL(fileURLWithPath: $0) }
let done = DispatchSemaphore(value: 0)

Task {
    do {
        let mix = AVMutableComposition()
        guard let track = mix.addMutableTrack(withMediaType: .video, preferredTrackID: kCMPersistentTrackID_Invalid) else {
            fail("no track could be made")
        }
        var cursor = CMTime.zero
        for url in chunks {
            let asset = AVURLAsset(url: url)
            guard let source = try await asset.loadTracks(withMediaType: .video).first else { fail("\(url.path) has no picture track") }
            let length = try await asset.load(.duration)
            try track.insertTimeRange(CMTimeRange(start: .zero, duration: length), of: source, at: cursor)
            cursor = CMTimeAdd(cursor, length)
        }
        try? FileManager.default.removeItem(at: out)
        guard let export = AVAssetExportSession(asset: mix, presetName: AVAssetExportPresetPassthrough) else { fail("no export session") }
        export.shouldOptimizeForNetworkUse = true
        try await export.export(to: out, as: .mp4)
        print(String(format: "written: %d chunks, %.2f s → %@", chunks.count, cursor.seconds, out.path))
        done.signal()
    } catch {
        fail("\(error)")
    }
}
done.wait()
