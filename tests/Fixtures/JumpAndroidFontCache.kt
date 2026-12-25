package com.nativephp.jumpclient

import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody
import okhttp3.ResponseBody.Companion.asResponseBody
import okio.Buffer
import java.io.File
import java.io.IOException
import java.io.RandomAccessFile

/** Standalone JVM fixture. Fake transport only, with a real bundled font and temporary files. */
fun main(args: Array<String>) {
    val face = requireNotNull(JumpFontFace.parse("snf1_Space_Grotesk_600"))
    check(face.asset == "SpaceGrotesk-SemiBold" && face.weight == 600)
    check(JumpFontFace.parse("snf1_M_PLUS_1_400")?.asset == "MPLUS1-Regular")
    listOf(
        "SpaceGrotesk-Regular", "snf1_A_650", "snf1_A_000", "snf1_.._400", "snf1_A__B_400",
        "snf1_A_400.ttf", "snf1_../A_400", "snf1_A_400\n", "snf1_" + "A".repeat(72) + "_400",
    ).forEach { check(JumpFontFace.parse(it) == null) }

    val directory = File(args[0])
    check(directory.mkdirs())
    val file = File(directory, "${face.token}.ttf")
    val bytes = File(args[1]).readBytes()
    var status = 200
    var calls = 0
    var body: () -> ResponseBody = { Buffer().write(bytes).asResponseBody() }
    val client = OkHttpClient.Builder().addInterceptor { chain ->
        val request = chain.request()
        check(request.method == "GET")
        check(request.url.toString() == "https://app.supernative.app/jump/fonts/snf1_Space_Grotesk_600.ttf")
        calls++
        Response.Builder().request(request).protocol(Protocol.HTTP_1_1)
            .code(status).message("test").body(body()).build()
    }.build()

    fun openStore() = JumpFontStore(directory, client)
    fun read(store: JumpFontStore) = store.load(face) { it.readBytes().contentEquals(bytes) }
    val interrupted = File(directory, "interrupted.part").apply { writeBytes(bytes.take(64).toByteArray()) }
    check(read(openStore()) == true && calls == 1)
    check(!interrupted.exists() && file.readBytes().contentEquals(bytes))
    // Recreate the store, so the only route to a cache hit is the private disk file.
    check(read(openStore()) == true && calls == 1)
    file.writeBytes(bytes.copyOf(120))
    check(read(openStore()) == true && calls == 2)
    check(file.delete())
    val store = openStore()
    fun rejected() {
        check(read(store) == null)
        check(directory.listFiles()!!.isEmpty())
    }
    check(store.load<Any>(face) { null } == null && !file.exists())
    status = 302
    rejected()
    status = 200
    body = { Buffer().writeUtf8("not a font at all").asResponseBody() }
    rejected()
    body = { Buffer().write(bytes).asResponseBody(contentLength = bytes.size.toLong() + 1) }
    rejected()
    body = { Buffer().write(bytes).asResponseBody(contentLength = 6L * 1024 * 1024) }
    rejected()
    body = { Buffer().write(bytes).write(ByteArray(5 * 1024 * 1024)).asResponseBody() }
    rejected()
    body = { throw IOException("Disconnected") }
    check(runCatching { read(store) }.exceptionOrNull() is IOException)
    check(directory.listFiles()!!.isEmpty())

    val large = List(7) { index ->
        File(directory, "snf1_Test${index}_400.ttf").also { f ->
            RandomAccessFile(f, "rw").use { it.setLength(5L * 1024 * 1024) }
            check(f.setLastModified(1_000_000L + index * 10_000L))
        }
    }
    openStore()
    check(!large.first().exists() && large.drop(1).all { it.exists() })
    println("Jump Android font cache passed")
}
