package com.nativephp.jumpclient

import okhttp3.OkHttpClient
import okhttp3.Request
import java.io.File
import java.io.RandomAccessFile
import java.util.concurrent.TimeUnit

/** Only SuperNative's explicit, versioned face tokens can trigger network I/O. */
internal class JumpFontFace private constructor(val token: String, val asset: String, val weight: Int) {
    companion object {
        private val pattern = Regex("snf1_([A-Za-z0-9]+(?:_[A-Za-z0-9]+)*)_([1-9]00)")
        private val weights = listOf(
            "Thin", "ExtraLight", "Light", "Regular", "Medium", "SemiBold", "Bold", "ExtraBold", "Black",
        )

        fun parse(token: String): JumpFontFace? {
            if (token.length > 80) return null
            val match = pattern.matchEntire(token) ?: return null
            val family = match.groupValues[1].replace("_", "")
            val weight = match.groupValues[2].toInt()
            return JumpFontFace(token, "$family-${weights[weight / 100 - 1]}", weight)
        }
    }
}

/** One private cache for all previews. Only the immutable face identity is persisted. */
internal class JumpFontStore(
    private val directory: File,
    private val client: OkHttpClient = OkHttpClient.Builder()
        .followRedirects(false)
        .followSslRedirects(false)
        .retryOnConnectionFailure(false)
        .connectTimeout(5, TimeUnit.SECONDS)
        .readTimeout(10, TimeUnit.SECONDS)
        .callTimeout(15, TimeUnit.SECONDS)
        .build(),
) {
    companion object {
        private const val MAX_FILE = 5L * 1024 * 1024
        private const val MAX_CACHE = 32L * 1024 * 1024
    }

    init {
        directory.mkdirs()
        directory.listFiles()?.filter { it.extension == "part" }?.forEach { it.delete() }
        trim()
    }

    /** The caller coalesces requests for the same token. Different faces may download in parallel. */
    fun <T : Any> load(face: JumpFontFace, decode: (File) -> T?): T? {
        val file = File(directory, "${face.token}.ttf")
        if (file.isFile) {
            read(file, decode)?.let {
                file.setLastModified(System.currentTimeMillis())
                return it
            }
            file.delete()
        }

        val request = Request.Builder()
            .url("https://app.supernative.app/jump/fonts/${face.token}.ttf")
            .get()
            .build()
        val temp = File.createTempFile("jump-", ".part", directory)
        try {
            client.newCall(request).execute().use { response ->
                if (response.code != 200) return null
                val body = response.body ?: return null
                val length = body.contentLength()
                if (length > MAX_FILE) return null
                body.byteStream().use { input ->
                    temp.outputStream().use { output ->
                        val buffer = ByteArray(DEFAULT_BUFFER_SIZE)
                        var total = 0L
                        while (true) {
                            val count = input.read(buffer)
                            if (count == -1) break
                            total += count
                            if (total > MAX_FILE) return null
                            output.write(buffer, 0, count)
                        }
                        if (length >= 0 && total != length) return null
                    }
                }
            }
            val loaded = read(temp, decode) ?: return null
            // Both paths are in the same private directory. Android rename is atomic.
            if (temp.renameTo(file)) trim()
            return loaded
        } finally {
            temp.delete()
        }
    }

    private fun <T : Any> read(file: File, decode: (File) -> T?): T? = try {
        if (file.length() !in 12L..MAX_FILE) null else {
            // Reject non-sfnt responses and out-of-range table records before platform decoding.
            RandomAccessFile(file, "r").use { font ->
                val signature = font.readInt()
                if (signature != 0x00010000 && signature != 0x4F54544F) return null
                val count = font.readUnsignedShort()
                if (count !in 1..256) return null
                font.seek(12)
                val tags = mutableSetOf<Int>()
                repeat(count) {
                    tags.add(font.readInt())
                    font.readInt() // checksum
                    val offset = font.readInt().toLong()
                    val size = font.readInt().toLong()
                    if (offset < 12 + 16 * count || size < 0 || offset + size > font.length()) return null
                }
                if (0x636D6170 !in tags || 0x68656164 !in tags || 0x6D617870 !in tags) return null // cmap, head, maxp
            }
            decode(file)
        }
    } catch (_: Exception) {
        null
    }

    @Synchronized
    private fun trim() {
        var total = 0L
        directory.listFiles()?.filter { it.extension == "ttf" }
            ?.sortedByDescending { it.lastModified() }
            ?.forEach { file ->
                total += file.length()
                if (total > MAX_CACHE) file.delete()
            }
    }
}
